<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Repositories\PricingRepository;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use InvalidArgumentException;

/**
 * Tell a user what a generation will cost before they submit it, and whether their
 * credits cover the most it could cost.
 */
final class EstimateGenerationCostUseCase extends BaseUseCase implements UseCaseInterface
{
    public function __construct(private readonly PricingRepository $pricing) {}

    /**
     * @return array<string, mixed> The estimated, lowest and highest price, with the token counts behind them.
     */
    public function handle(mixed ...$arguments): mixed
    {
        [$prompt, $size, $quality, $referenceImages] = $arguments + [null, null, null, null];

        if (! is_string($prompt) || ! is_string($size) || ! is_string($quality) || ! is_int($referenceImages)) {
            throw new InvalidArgumentException('EstimateGenerationCostUseCase expects a prompt, size, quality and reference image count.');
        }

        return $this->pricing->estimate($prompt, $size, $quality, $referenceImages);
    }
}
