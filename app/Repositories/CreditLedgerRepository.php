<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Entities\LedgerEntryType;
use App\Entities\Money;
use App\Models\CreditLedgerEntry;
use App\Models\Generation;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\RepositoryInterface;

/**
 * The append-only record of every credit a user gained or spent.
 * Entries are never edited or deleted, and a balance is simply their sum.
 */
final class CreditLedgerRepository implements RepositoryInterface
{
    public function __construct(private readonly GenerationRepository $generations) {}

    /**
     * A user's credits, in nanodollars: what they own, what is held for their running
     * generations, and what is left to spend.
     *
     * The one definition of "available". The header, the credits page and the check
     * before a generation is created all read it from here.
     *
     * @return array{balance_nanos: int, reserved_nanos: int, available_nanos: int}
     */
    public function credits(int $userId): array
    {
        $balance = (int) CreditLedgerEntry::query()->where('user_id', $userId)->sum('amount_nanos');
        $reserved = $this->generations->reservedNanos($userId);

        return [
            'balance_nanos' => $balance,
            'reserved_nanos' => $reserved,
            'available_nanos' => $balance - $reserved,
        ];
    }

    public function addPurchase(int $userId, int $dollars): void
    {
        $this->credit($userId, LedgerEntryType::Purchase, Money::fromDollars($dollars));
    }

    public function addWelcomeBonus(int $userId, int $dollars): void
    {
        $this->credit($userId, LedgerEntryType::WelcomeBonus, Money::fromDollars($dollars));
    }

    /**
     * Charge a user for a succeeded generation.
     *
     * A generation can be charged once and only once: asking again changes nothing, and
     * the unique index on (generation_id, type) enforces it even under a race.
     *
     * The user is null when the account was deleted while the generation was running:
     * the charge is still recorded, so the ledger keeps matching the generations.
     */
    public function chargeForGeneration(?int $userId, string $generationId, int $priceNanos): void
    {
        CreditLedgerEntry::query()->firstOrCreate(
            ['generation_id' => $generationId, 'type' => LedgerEntryType::GenerationCharge->value],
            ['user_id' => $userId, 'amount_nanos' => -$priceNanos],
        );
    }

    /**
     * @return list<array{id: int, type: string, amount_nanos: int, generation_id: string|null, prompt: string|null, created_at: string|null}>
     */
    public function latestForUser(int $userId, int $limit): array
    {
        $entries = CreditLedgerEntry::query()
            ->where('user_id', $userId)
            ->latest('id')
            ->limit($limit)
            ->get();

        // Charges are shown with the prompt of the generation they paid for.
        $prompts = Generation::query()
            ->whereKey($entries->pluck('generation_id')->filter()->all())
            ->pluck('prompt', 'id');

        return array_values($entries->map(fn (CreditLedgerEntry $entry): array => [
            'id' => $entry->id,
            'type' => $entry->type,
            'amount_nanos' => $entry->amount_nanos,
            'generation_id' => $entry->generation_id,
            'prompt' => $entry->generation_id === null ? null : $prompts->get($entry->generation_id),
            'created_at' => $entry->created_at?->toIso8601String(),
        ])->all());
    }

    private function credit(int $userId, LedgerEntryType $type, Money $amount): void
    {
        CreditLedgerEntry::query()->create([
            'user_id' => $userId,
            'type' => $type->value,
            'amount_nanos' => $amount->nanos,
        ]);
    }
}
