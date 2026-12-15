<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Exceptions\InsufficientCreditsException;
use App\Repositories\CreditLedgerRepository;
use App\Repositories\GenerationRepository;
use App\Repositories\PricingRepository;
use App\Repositories\TransactionRepository;
use App\Repositories\UserRepository;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use InvalidArgumentException;

/**
 * Accept a user's request for an image.
 *
 * Nothing is sent to Pixelforge here. We quote the price, hold the most it could cost
 * from the user's credits, save the generation as queued, and let the line of waiting
 * generations move, so the user gets an instant answer whatever Pixelforge is doing.
 */
final class CreateGenerationUseCase extends BaseUseCase implements UseCaseInterface
{
    public function __construct(
        private readonly PricingRepository $pricing,
        private readonly TransactionRepository $transactions,
        private readonly UserRepository $users,
        private readonly CreditLedgerRepository $ledger,
        private readonly GenerationRepository $generations,
        private readonly StartWaitingGenerationsUseCase $startWaitingGenerations,
    ) {}

    /**
     * @return string The new generation's id.
     */
    public function handle(mixed ...$arguments): mixed
    {
        [$userId, $prompt, $size, $quality, $referenceImages] = $arguments + [null, null, null, null, null];

        if (! is_int($userId) || ! is_string($prompt) || ! is_string($size) || ! is_string($quality) || ! is_array($referenceImages)) {
            throw new InvalidArgumentException('CreateGenerationUseCase expects a user id, prompt, size, quality and reference image URLs.');
        }

        return $this->create($userId, $prompt, $size, $quality, array_values(array_filter($referenceImages, is_string(...))));
    }

    /**
     * @param  list<string>  $referenceImages
     */
    private function create(int $userId, string $prompt, string $size, string $quality, array $referenceImages): string
    {
        $estimate = $this->pricing->estimate($prompt, $size, $quality, count($referenceImages));

        $generationId = $this->transactions->run(function () use ($userId, $prompt, $size, $quality, $referenceImages, $estimate): string {
            // One spend at a time per user, so two tabs can't both spend the same credits.
            $this->users->lock($userId);

            // The actual price is only known at the end, so the user must be able to afford
            // the highest it can be. That amount stays held while the generation runs.
            $available = $this->ledger->credits($userId)['available_nanos'];

            if ($estimate['max_price_nanos'] > $available) {
                throw new InsufficientCreditsException($estimate['max_price_nanos'], $available);
            }

            return $this->generations->create($userId, $prompt, $size, $quality, $referenceImages, $estimate);
        });

        // It joins the line behind any generation already waiting for a slot. With a slot
        // free and nobody ahead, that means it is handed to the queue right now.
        $this->startWaitingGenerations->run();

        return $generationId;
    }
}
