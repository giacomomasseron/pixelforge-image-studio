<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Entities\Money;
use App\Exceptions\PixelforgeException;
use App\Services\PixelforgeService;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\RepositoryInterface;

/**
 * What Pixelforge says it billed us: the source of truth our own records must match.
 */
final class ProviderUsageRepository implements RepositoryInterface
{
    public function __construct(private readonly PixelforgeService $pixelforge) {}

    /**
     * Pixelforge's bill per UTC day, in nanodollars, keyed by date (YYYY-MM-DD).
     *
     * @return array<string, int>
     *
     * @throws PixelforgeException
     */
    public function dailyCostNanos(string $startDate, string $endDate): array
    {
        $usage = $this->pixelforge->usage($startDate, $endDate);
        $costs = [];

        foreach (is_array($usage['data'] ?? null) ? $usage['data'] : [] as $day) {
            if (is_array($day) && is_string($day['date'] ?? null) && is_string($day['cost_usd'] ?? null)) {
                $costs[$day['date']] = Money::fromDecimal($day['cost_usd'])->nanos;
            }
        }

        return $costs;
    }
}
