<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Repositories\CreditLedgerRepository;
use App\Repositories\GenerationRepository;
use App\Repositories\TransactionRepository;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use InvalidArgumentException;

/**
 * Bring one of our generations up to date with a generation object from Pixelforge,
 * and charge the user when it has just succeeded.
 *
 * Every path that learns something from Pixelforge ends up here: webhooks, polling and
 * the create call. So there is exactly one place where a generation changes status and
 * exactly one place where money moves.
 */
final class SyncGenerationUseCase extends BaseUseCase implements UseCaseInterface
{
    public function __construct(
        private readonly TransactionRepository $transactions,
        private readonly GenerationRepository $generations,
        private readonly CreditLedgerRepository $ledger,
        private readonly StartWaitingGenerationsUseCase $startWaitingGenerations,
    ) {}

    /**
     * @return bool Whether the generation moved to a new status.
     */
    public function handle(mixed ...$arguments): mixed
    {
        $providerGeneration = $arguments[0] ?? null;

        if (! is_array($providerGeneration)) {
            throw new InvalidArgumentException('SyncGenerationUseCase expects a Pixelforge generation object.');
        }

        return $this->sync($providerGeneration);
    }

    /**
     * @param  array<array-key, mixed>  $providerGeneration
     */
    private function sync(array $providerGeneration): bool
    {
        // The status change and the charge commit together or not at all.
        $moved = $this->transactions->run(function () use ($providerGeneration): ?array {
            $moved = $this->generations->applyProviderState($providerGeneration);

            // Null when nothing changed: a repeated or out-of-date event, so nothing to charge.
            if ($moved !== null && $moved['charge_nanos'] > 0) {
                $this->ledger->chargeForGeneration($moved['user_id'], $moved['generation_id'], $moved['charge_nanos']);
            }

            return $moved;
        });

        // A finished generation frees one of Pixelforge's slots for whoever waited longest.
        if ($moved !== null && $moved['finished']) {
            $this->startWaitingGenerations->run();
        }

        return $moved !== null;
    }
}
