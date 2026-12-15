<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Repositories\CreditLedgerRepository;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use InvalidArgumentException;

/**
 * Give a newly registered user a few credits, so they can generate straight away.
 */
final class GrantWelcomeCreditsUseCase extends BaseUseCase implements UseCaseInterface
{
    public function __construct(private readonly CreditLedgerRepository $ledger) {}

    public function handle(mixed ...$arguments): mixed
    {
        $userId = $arguments[0] ?? null;

        if (! is_int($userId)) {
            throw new InvalidArgumentException('GrantWelcomeCreditsUseCase expects a user id.');
        }

        $dollars = (int) config('credits.welcome_bonus_dollars');

        if ($dollars > 0) {
            $this->ledger->addWelcomeBonus($userId, $dollars);
        }

        return null;
    }
}
