<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Repositories\GenerationRepository;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use InvalidArgumentException;

/**
 * Stop waiting for a generation that never reached Pixelforge. It fails for free.
 *
 * A generation whose submission got no clear answer is left alone: Pixelforge may have
 * it, so only Pixelforge can settle it (see ReconcileGenerationsUseCase).
 */
final class AbandonGenerationUseCase extends BaseUseCase implements UseCaseInterface
{
    public function __construct(private readonly GenerationRepository $generations) {}

    /**
     * @return bool Whether the generation was still waiting and is now failed.
     */
    public function handle(mixed ...$arguments): mixed
    {
        $generationId = $arguments[0] ?? null;

        if (! is_string($generationId)) {
            throw new InvalidArgumentException('AbandonGenerationUseCase expects a generation id.');
        }

        return $this->generations->abandonBeforeSubmission(
            $generationId,
            'submission_timeout',
            'Pixelforge was too busy to start this generation in time. Please try again.',
        );
    }
}
