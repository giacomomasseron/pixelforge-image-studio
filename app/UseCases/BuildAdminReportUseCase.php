<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Exceptions\PixelforgeException;
use App\Repositories\GenerationRepository;
use App\Repositories\ProviderUsageRepository;
use App\Repositories\UserRepository;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use InvalidArgumentException;

/**
 * The operators' report: what users were charged, what Pixelforge charged us and the
 * profit, for each UTC day and each user, checked against Pixelforge's own usage report.
 */
final class BuildAdminReportUseCase extends BaseUseCase implements UseCaseInterface
{
    public function __construct(
        private readonly GenerationRepository $generations,
        private readonly UserRepository $users,
        private readonly ProviderUsageRepository $providerUsage,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(mixed ...$arguments): mixed
    {
        [$startDate, $endDate] = $arguments + [null, null];

        if (! is_string($startDate) || ! is_string($endDate)) {
            throw new InvalidArgumentException('BuildAdminReportUseCase expects a start and an end date (YYYY-MM-DD).');
        }

        return $this->build($startDate, $endDate);
    }

    /**
     * @return array<string, mixed>
     */
    private function build(string $startDate, string $endDate): array
    {
        $rows = $this->generations->dailyTotalsByUser($startDate, $endDate);
        $people = $this->users->namesAndEmails(array_values(array_unique(array_filter(array_column($rows, 'user_id'), is_int(...)))));

        // What Pixelforge says it billed, or null when it can't be reached. The report is
        // still shown without it, only the comparison is missing.
        try {
            $pixelforgeCosts = $this->providerUsage->dailyCostNanos($startDate, $endDate);
        } catch (PixelforgeException $exception) {
            report($exception);
            $pixelforgeCosts = null;
        }

        $days = [];
        $users = [];
        $total = $this->emptyTotals();

        foreach ($rows as $row) {
            // Generations outlive their user, so that deleting an account can't change the books.
            $userKey = $row['user_id'] ?? 'deleted';
            $person = $people[$userKey] ?? ['name' => 'Deleted user', 'email' => ''];

            $days[$row['date']] ??= ['date' => $row['date'], ...$this->emptyTotals(), 'users' => []];
            $days[$row['date']] = $this->add($days[$row['date']], $row);
            $days[$row['date']]['users'][] = ['user_id' => $row['user_id'], ...$person, ...$this->add($this->emptyTotals(), $row)];

            $users[$userKey] ??= ['user_id' => $row['user_id'], ...$person, ...$this->emptyTotals()];
            $users[$userKey] = $this->add($users[$userKey], $row);

            $total = $this->add($total, $row);
        }

        // A day Pixelforge billed but we have nothing for must show up too: that is
        // exactly the kind of mismatch this report exists to reveal.
        foreach ($pixelforgeCosts ?? [] as $date => $costNanos) {
            if ($costNanos > 0) {
                $days[$date] ??= ['date' => $date, ...$this->emptyTotals(), 'users' => []];
            }
        }

        foreach ($days as $date => $day) {
            $days[$date]['pixelforge_cost_nanos'] = $pixelforgeCosts === null ? null : ($pixelforgeCosts[$date] ?? 0);
            $days[$date]['matches_pixelforge'] = $pixelforgeCosts === null
                ? null
                : $day['provider_cost_nanos'] === ($pixelforgeCosts[$date] ?? 0);
        }

        krsort($days);
        usort($users, fn (array $a, array $b): int => $b['spend_nanos'] <=> $a['spend_nanos']);

        $pixelforgeTotal = $pixelforgeCosts === null ? null : array_sum($pixelforgeCosts);

        return [
            'start_date' => $startDate,
            'end_date' => $endDate,
            'days' => array_values($days),
            'users' => $users,
            'total' => [
                ...$total,
                'pixelforge_cost_nanos' => $pixelforgeTotal,
                'matches_pixelforge' => $pixelforgeTotal === null ? null : $total['provider_cost_nanos'] === $pixelforgeTotal,
            ],
            'pixelforge_available' => $pixelforgeCosts !== null,
        ];
    }

    /**
     * @return array{generations: int, spend_nanos: int, provider_cost_nanos: int, profit_nanos: int}
     */
    private function emptyTotals(): array
    {
        return ['generations' => 0, 'spend_nanos' => 0, 'provider_cost_nanos' => 0, 'profit_nanos' => 0];
    }

    /**
     * @template TTotals of array<string, mixed>
     *
     * @param  TTotals  $totals
     * @param  array{generations: int, spend_nanos: int, provider_cost_nanos: int, ...}  $row
     * @return TTotals
     */
    private function add(array $totals, array $row): array
    {
        $totals['generations'] += $row['generations'];
        $totals['spend_nanos'] += $row['spend_nanos'];
        $totals['provider_cost_nanos'] += $row['provider_cost_nanos'];
        $totals['profit_nanos'] = $totals['spend_nanos'] - $totals['provider_cost_nanos'];

        return $totals;
    }
}
