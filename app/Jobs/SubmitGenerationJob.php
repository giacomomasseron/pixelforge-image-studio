<?php

declare(strict_types=1);

namespace App\Jobs;

use App\UseCases\AbandonGenerationUseCase;
use App\UseCases\SubmitGenerationUseCase;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends one generation to Pixelforge, in the background.
 *
 * When Pixelforge refuses for now, the job puts itself back on the queue and tries again
 * later, until the deadline below. The decisions live in SubmitGenerationUseCase.
 *
 * Unique per generation: while one of these is queued or backing off, asking for another
 * changes nothing. That is what lets StartWaitingGenerationsUseCase be called freely,
 * and what keeps a second job from ignoring the wait Pixelforge asked the first one for.
 */
final class SubmitGenerationJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // Longer than the job can live, so the lock only expires if a worker died holding it.
    public int $uniqueFor = 1200;

    // Unexpected errors (not Pixelforge refusals, which are handled) are retried a few times.
    public int $maxExceptions = 3;

    public int $backoff = 5;

    public function __construct(public readonly string $generationId) {}

    public function handle(SubmitGenerationUseCase $submitGeneration): void
    {
        $retryAfter = $submitGeneration->run($this->generationId);

        if (is_int($retryAfter)) {
            $this->release($retryAfter);
        }
    }

    public function uniqueId(): string
    {
        return $this->generationId;
    }

    /**
     * Being refused for a while is normal, but not forever.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(config('pixelforge.submit_deadline_minutes'));
    }

    /**
     * The deadline passed or the job kept crashing: close the generation, at no cost.
     */
    public function failed(?Throwable $exception): void
    {
        app(AbandonGenerationUseCase::class)->run($this->generationId);
    }
}
