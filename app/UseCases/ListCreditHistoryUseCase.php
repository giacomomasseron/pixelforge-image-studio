<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Repositories\CreditLedgerRepository;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use InvalidArgumentException;

/**
 * The latest credits a user gained and spent.
 */
final class ListCreditHistoryUseCase extends BaseUseCase implements UseCaseInterface
{
    private const LIMIT = 50;

    public function __construct(private readonly CreditLedgerRepository $ledger) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function handle(mixed ...$arguments): mixed
    {
        $userId = $arguments[0] ?? null;

        if (! is_int($userId)) {
            throw new InvalidArgumentException('ListCreditHistoryUseCase expects a user id.');
        }

        return $this->ledger->latestForUser($userId, self::LIMIT);
    }
}
