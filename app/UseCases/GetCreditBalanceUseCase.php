<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Repositories\CreditLedgerRepository;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use InvalidArgumentException;

/**
 * A user's credits: what they own, what is held for running generations, and what is
 * left to spend. All in nanodollars.
 */
final class GetCreditBalanceUseCase extends BaseUseCase implements UseCaseInterface
{
    public function __construct(private readonly CreditLedgerRepository $ledger) {}

    /**
     * @return array{balance_nanos: int, reserved_nanos: int, available_nanos: int}
     */
    public function handle(mixed ...$arguments): mixed
    {
        $userId = $arguments[0] ?? null;

        if (! is_int($userId)) {
            throw new InvalidArgumentException('GetCreditBalanceUseCase expects a user id.');
        }

        return $this->ledger->credits($userId);
    }
}
