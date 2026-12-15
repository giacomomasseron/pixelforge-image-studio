<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Repositories\CreditLedgerRepository;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use InvalidArgumentException;

/**
 * Add a pack of credits to a user's account. A fake purchase: no payment is taken.
 */
final class PurchaseCreditsUseCase extends BaseUseCase implements UseCaseInterface
{
    public function __construct(private readonly CreditLedgerRepository $ledger) {}

    public function handle(mixed ...$arguments): mixed
    {
        [$userId, $dollars] = $arguments + [null, null];

        if (! is_int($userId) || ! is_int($dollars) || $dollars < 1) {
            throw new InvalidArgumentException('PurchaseCreditsUseCase expects a user id and a positive number of dollars.');
        }

        $this->ledger->addPurchase($userId, $dollars);

        return null;
    }
}
