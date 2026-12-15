<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Jobs\SubmitGenerationJob;
use App\Repositories\GenerationRepository;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;

/**
 * Hand the generations that are next in line to the queue, one per free slot.
 *
 * Pixelforge runs only a few generations at once, so the rest wait with us, oldest
 * first. This is called whenever the line can move: a generation was created, one
 * finished, or one was refused. The scheduled reconcile calls it too, in case one of
 * those moments was missed.
 */
final class StartWaitingGenerationsUseCase extends BaseUseCase implements UseCaseInterface
{
    public function __construct(private readonly GenerationRepository $generations) {}

    /**
     * @return int How many generations were handed to the queue.
     */
    public function handle(mixed ...$arguments): mixed
    {
        $freeSlots = config('pixelforge.max_concurrent_generations') - $this->generations->countRunningAtProvider();

        if ($freeSlots <= 0) {
            return 0;
        }

        $generationIds = $this->generations->idsNextInLine($freeSlots);

        foreach ($generationIds as $generationId) {
            // After the commit, so the job sees the same state we just decided on. The job
            // is unique per generation: one that is already on its way is not queued twice.
            SubmitGenerationJob::dispatch($generationId)->afterCommit();
        }

        return count($generationIds);
    }
}
