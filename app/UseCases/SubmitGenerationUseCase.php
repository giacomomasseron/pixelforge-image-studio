<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Exceptions\PixelforgeException;
use App\Repositories\GenerationRepository;
use App\Services\PixelforgeService;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Send a queued generation to Pixelforge.
 *
 * Returns null when there is nothing more to do for now, or the number of seconds to
 * wait before trying again. It is safe to call any number of times for the same generation.
 */
final class SubmitGenerationUseCase extends BaseUseCase implements UseCaseInterface
{
    private const SLOT_WAIT_SECONDS = 5;

    private const LONGEST_BACKOFF_SECONDS = 60;

    public function __construct(
        private readonly GenerationRepository $generations,
        private readonly PixelforgeService $pixelforge,
        private readonly SyncGenerationUseCase $syncGeneration,
        private readonly StartWaitingGenerationsUseCase $startWaitingGenerations,
    ) {}

    /**
     * @return int|null Seconds to wait before running again, or null when there is nothing more to do for now.
     */
    public function handle(mixed ...$arguments): mixed
    {
        $generationId = $arguments[0] ?? null;

        if (! is_string($generationId)) {
            throw new InvalidArgumentException('SubmitGenerationUseCase expects a generation id.');
        }

        return $this->submit($generationId);
    }

    private function submit(string $generationId): ?int
    {
        $generation = $this->generations->findAwaitingSubmission($generationId);

        if ($generation === null) {
            return null;
        }

        // Pixelforge only runs a few generations at once for the whole account. When we
        // know the slots are taken there is nothing to do yet: asking anyway would be
        // refused, and every refused request still counts against the per-minute limit.
        // The generation stays queued and is started again when a slot frees
        // (StartWaitingGenerationsUseCase), so nothing polls in the meantime.
        //
        // A generation with an unanswered submission skips this: it may already hold a
        // slot at Pixelforge, and only sending the request again can tell us.
        if (! $generation['submission_uncertain'] && $this->generations->countRunningAtProvider() >= config('pixelforge.max_concurrent_generations')) {
            return null;
        }

        $parameters = [
            'prompt' => $generation['prompt'],
            'size' => $generation['size'],
            'quality' => $generation['quality'],
            'metadata' => $generation['metadata'],
        ];

        if ($generation['reference_images'] !== []) {
            $parameters['reference_images'] = $generation['reference_images'];
        }

        try {
            // Our own id is the idempotency key. If a request times out after Pixelforge
            // accepted it, the retry gets that same generation back instead of a second one.
            $providerGeneration = $this->pixelforge->createGeneration($parameters, $generation['id']);
        } catch (PixelforgeException $exception) {
            return $this->afterRefusal($generation['id'], $generation['submit_attempts'], $generation['submission_uncertain'], $exception);
        }

        try {
            $this->syncGeneration->run($providerGeneration);
        } catch (Throwable $exception) {
            // Pixelforge has the generation but we failed to record it. Until a retry
            // manages to, it must not be closed as if nothing had been created.
            $this->generations->markSubmissionUncertain($generation['id']);

            throw $exception;
        }

        return null;
    }

    private function afterRefusal(string $generationId, int $earlierAttempts, bool $uncertain, PixelforgeException $exception): ?int
    {
        // Another key or environment of the same account is using the slots. Not a failure.
        if ($exception->isConcurrencyLimit()) {
            return $exception->retryAfter ?? self::SLOT_WAIT_SECONDS;
        }

        // No answer, or one we can't read: Pixelforge may have created the generation.
        if ($exception->isAmbiguous() && ! $uncertain) {
            $this->generations->markSubmissionUncertain($generationId);
            $uncertain = true;
        }

        $attempts = $earlierAttempts + 1;

        // Overloads, per-minute limits and network errors: wait at least as long as
        // Pixelforge asks, back off further each time, and give up after a few attempts.
        //
        // Unless the generation may already exist at Pixelforge: then we never give up on
        // our own. We keep sending the same request, which the Idempotency-Key makes safe,
        // until Pixelforge answers with the generation or a final rejection.
        if ($exception->isRetryable() && ($uncertain || $attempts < config('pixelforge.max_submit_attempts'))) {
            $this->generations->recordSubmitAttempt($generationId);

            return max($exception->retryAfter ?? 0, min(self::LONGEST_BACKOFF_SECONDS, 2 ** min($attempts, 6)));
        }

        Log::warning('Pixelforge did not accept a generation.', [
            'generation_id' => $generationId,
            'status' => $exception->status,
            'code' => $exception->errorCode,
            'message' => $exception->getMessage(),
            'attempts' => $attempts,
        ]);

        // Nothing was created at Pixelforge, so nothing is billed: the generation fails for
        // free. We know because every attempt was answered with a refusal, or because this
        // one was final: had an earlier, unanswered attempt gone through, the same
        // Idempotency-Key would have returned that generation instead of a rejection.
        $this->generations->failBeforeSubmission($generationId, $exception->errorCode, $this->explain($exception));

        // It never took a slot, so the next generation in line can have its turn.
        $this->startWaitingGenerations->run();

        return null;
    }

    private function explain(PixelforgeException $exception): string
    {
        return match ($exception->errorCode) {
            'content_policy_violation' => 'Pixelforge rejected this prompt under its content policy.',
            'daily_limit_exceeded' => 'Today\'s generation limit has been reached. It resets at midnight UTC.',
            'overloaded' => 'Pixelforge is overloaded right now. Please try again in a moment.',
            'rate_limit_exceeded' => 'Pixelforge is receiving too many requests right now. Please try again in a moment.',
            'connection_error' => 'Pixelforge could not be reached. Please try again in a moment.',
            default => 'Pixelforge could not accept this generation.',
        };
    }
}
