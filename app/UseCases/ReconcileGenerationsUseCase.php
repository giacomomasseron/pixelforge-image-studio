<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Exceptions\PixelforgeException;
use App\Repositories\GenerationRepository;
use App\Services\PixelforgeService;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use Throwable;

/**
 * The safety net behind webhooks, run on a schedule.
 *
 * Webhook delivery is not guaranteed, so any generation we haven't heard about for a
 * while is fetched from Pixelforge and synced exactly as a webhook would have been.
 */
final class ReconcileGenerationsUseCase extends BaseUseCase implements UseCaseInterface
{
    // A few per run keeps polling far below Pixelforge's 60 requests per minute.
    private const POLLS_PER_RUN = 10;

    private const RESUBMISSIONS_PER_RUN = 5;

    public function __construct(
        private readonly GenerationRepository $generations,
        private readonly PixelforgeService $pixelforge,
        private readonly SyncGenerationUseCase $syncGeneration,
        private readonly AbandonGenerationUseCase $abandonGeneration,
        private readonly SubmitGenerationUseCase $submitGeneration,
        private readonly StartWaitingGenerationsUseCase $startWaitingGenerations,
    ) {}

    /**
     * @return int How many generations were polled.
     */
    public function handle(mixed ...$arguments): mixed
    {
        $deadlineMinutes = config('pixelforge.submit_deadline_minutes');

        // Waiting for a slot is normal, but not forever.
        foreach ($this->generations->idsNeverSubmitted($deadlineMinutes) as $generationId) {
            $this->abandonGeneration->run($generationId);
        }

        // Normally the line moves the moment a slot frees. This catches a missed moment.
        $this->startWaitingGenerations->run();

        // A little later than the deadline: by then the submit job has ended for sure.
        $this->settleUncertainSubmissions($deadlineMinutes + 5);

        $polled = 0;

        foreach ($this->generations->providerIdsToPoll(config('pixelforge.poll_after_seconds'), self::POLLS_PER_RUN) as $providerId) {
            try {
                $this->syncGeneration->run($this->pixelforge->retrieveGeneration($providerId));
                $polled++;
            } catch (Throwable $exception) {
                report($exception);

                // Rate limited or struggling: stop here and try again on the next run.
                if ($exception instanceof PixelforgeException && $exception->isRetryable()) {
                    break;
                }

                // Anything else is a problem with this one generation (Pixelforge doesn't
                // know it, or sent something we can't read). It goes to the back of the
                // line so that it can't keep the others from being polled.
                $this->generations->markPolled($providerId);
            }
        }

        return $polled;
    }

    /**
     * Generations that may or may not exist at Pixelforge, because a submit attempt was
     * never answered. We have no Pixelforge id to poll, so we send the request again:
     * the Idempotency-Key returns the generation if it exists, and creates it if not.
     */
    private function settleUncertainSubmissions(int $afterMinutes): void
    {
        foreach ($this->generations->idsWithUncertainSubmission($afterMinutes, self::RESUBMISSIONS_PER_RUN) as $generationId) {
            try {
                // Not settled yet, so Pixelforge still can't answer: leave the rest for the next run.
                if ($this->submitGeneration->run($generationId) !== null) {
                    break;
                }
            } catch (Throwable $exception) {
                report($exception);

                // Counted as an attempt so that the next run starts with a different one.
                $this->generations->recordSubmitAttempt($generationId);
            }
        }
    }
}
