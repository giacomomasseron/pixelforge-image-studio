<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Entities\GenerationStatus;
use App\Entities\ProviderGeneration;
use App\Models\Generation;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\RepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Stores our generations and moves them through their lifecycle.
 */
final class GenerationRepository implements RepositoryInterface
{
    /**
     * Create a generation in the queued status, with the price we quoted for it.
     *
     * @param  list<string>  $referenceImages
     * @param  array{estimated_price_nanos: int, max_price_nanos: int, markup_bps: int, ...}  $estimate
     * @return string The new generation's id.
     */
    public function create(int $userId, string $prompt, string $size, string $quality, array $referenceImages, array $estimate): string
    {
        $generation = new Generation;

        // forceFill, here and below: the generated model leaves its JSON columns
        // (reference_images, rates) out of #[Fillable], and every key is set by our own code.
        $generation->forceFill([
            'user_id' => $userId,
            'status' => GenerationStatus::Queued->value,
            'prompt' => $prompt,
            'size' => $size,
            'quality' => $quality,
            'reference_images' => $referenceImages,
            'markup_bps' => $estimate['markup_bps'],
            'estimated_price_nanos' => $estimate['estimated_price_nanos'],
            'max_price_nanos' => $estimate['max_price_nanos'],
        ])->save();

        return $generation->id;
    }

    /**
     * What we need to send a generation to Pixelforge, or null if it no longer needs sending
     * (it is unknown, already accepted by Pixelforge, or already closed).
     *
     * @return array{id: string, prompt: string, size: string, quality: string, reference_images: list<string>, metadata: array<string, string>, submit_attempts: int, submission_uncertain: bool}|null
     */
    public function findAwaitingSubmission(string $id): ?array
    {
        $generation = Generation::query()
            ->whereKey($id)
            ->whereNull('provider_id')
            ->where('status', GenerationStatus::Queued->value)
            ->first();

        if ($generation === null) {
            return null;
        }

        return [
            'id' => $generation->id,
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'reference_images' => $this->referenceImages($generation),
            // Our own id travels with the generation, under the key we look it up by when
            // Pixelforge sends it back: a webhook can then be matched before the create call returns.
            'metadata' => [ProviderGeneration::LOCAL_ID_METADATA_KEY => $generation->id],
            'submit_attempts' => $generation->submit_attempts,
            'submission_uncertain' => $generation->submission_uncertain_at !== null,
        ];
    }

    /**
     * How many of our generations Pixelforge is working on right now.
     */
    public function countRunningAtProvider(): int
    {
        return Generation::query()
            ->whereNotNull('provider_id')
            ->whereIn('status', GenerationStatus::inFlightValues())
            ->count();
    }

    public function recordSubmitAttempt(string $id): void
    {
        Generation::query()->whereKey($id)->increment('submit_attempts');
    }

    /**
     * Remember that a submit attempt got no clear answer: Pixelforge may have created the
     * generation. It is kept in flight until Pixelforge says what happened to it.
     */
    public function markSubmissionUncertain(string $id): void
    {
        Generation::query()
            ->whereKey($id)
            ->whereNull('submission_uncertain_at')
            ->update(['submission_uncertain_at' => now(), 'updated_at' => now()]);
    }

    /**
     * The credits held for a user's running generations: the most each one could cost.
     * The hold disappears by itself the moment a generation succeeds or fails.
     */
    public function reservedNanos(int $userId): int
    {
        return (int) Generation::query()
            ->where('user_id', $userId)
            ->whereIn('status', GenerationStatus::inFlightValues())
            ->sum('max_price_nanos');
    }

    /**
     * Bring one of our generations up to date with what Pixelforge reports.
     *
     * Must run inside a transaction: the row is locked so that a webhook, a poll and the
     * create call can't all act on the same generation at once.
     *
     * Returns the generation only when it actually moved to a new status, which is what
     * makes repeated and out-of-order events harmless: the second "succeeded", or a late
     * "processing", changes nothing and returns null.
     *
     * @param  array<array-key, mixed>  $providerGeneration  A Pixelforge generation object.
     * @return array{generation_id: string, user_id: int|null, charge_nanos: int, finished: bool}|null charge_nanos is what the
     *                                                                                                 user now owes: zero unless the generation just succeeded. user_id is null once the account
     *                                                                                                 was deleted. finished means it no longer takes up one of Pixelforge's slots.
     */
    public function applyProviderState(array $providerGeneration): ?array
    {
        $provider = ProviderGeneration::fromArray($providerGeneration);
        $generation = $this->lockMatching($provider);

        if ($generation === null) {
            return null;
        }

        // Until Pixelforge has told us about a generation, we only know it as queued. That
        // also covers a generation we gave up submitting which Pixelforge had accepted
        // after all: what Pixelforge reports (and bills) wins over our own guess.
        $current = $generation->provider_id === null
            ? GenerationStatus::Queued
            : GenerationStatus::from($generation->status);

        $changes = ['synced_at' => now()];

        if ($generation->provider_id === null) {
            $changes['provider_id'] = $provider->id;
            $changes['submitted_at'] = now();
            $changes['status'] = GenerationStatus::Queued->value;
            $changes['completed_at'] = null;
            $changes['error_code'] = null;
            $changes['error_message'] = null;
            $changes['price_nanos'] = null;
            $changes['provider_cost_nanos'] = null;
        }

        if (! $current->canAdvanceTo($provider->status)) {
            $generation->forceFill($changes)->save();

            return null;
        }

        $changes['status'] = $provider->status->value;
        $changes['started_at'] = $provider->startedAt;

        if ($provider->status === GenerationStatus::Succeeded) {
            // The only place a price is ever set: Pixelforge's cost for the tokens actually
            // used, plus the markup that was in force when the user was quoted.
            $cost = $provider->cost();

            $changes['input_text_tokens'] = $provider->usage?->inputText;
            $changes['input_image_tokens'] = $provider->usage?->inputImage;
            $changes['output_tokens'] = $provider->usage?->output;
            $changes['reasoning_tokens'] = $provider->usage?->reasoning;
            $changes['rates'] = $provider->rates?->toArray();
            $changes['provider_cost_nanos'] = $cost->nanos;
            $changes['price_nanos'] = $cost->withMarkup($generation->markup_bps)->nanos;
            $changes['image_url'] = $provider->imageUrl;
            $changes['image_url_expires_at'] = $provider->imageUrlExpiresAt;
            $changes['completed_at'] = $provider->completedAt ?? now();
        }

        if ($provider->status === GenerationStatus::Failed) {
            // Failed generations are never billed by Pixelforge, and cost the user nothing.
            $changes['error_code'] = $provider->errorCode ?? 'generation_failed';
            $changes['error_message'] = $provider->errorMessage ?? 'Pixelforge could not produce this image.';
            $changes['provider_cost_nanos'] = 0;
            $changes['price_nanos'] = 0;
            $changes['completed_at'] = $provider->completedAt ?? now();
        }

        $generation->forceFill($changes)->save();

        return [
            'generation_id' => $generation->id,
            'user_id' => $generation->user_id,
            'charge_nanos' => $changes['price_nanos'] ?? 0,
            'finished' => $provider->status->isFinal(),
        ];
    }

    /**
     * Close a generation that Pixelforge refused. It costs nothing.
     */
    public function failBeforeSubmission(string $id, string $errorCode, string $errorMessage): bool
    {
        return $this->closeUnsubmitted($this->unsubmitted($id), $errorCode, $errorMessage);
    }

    /**
     * Close a generation we stopped waiting for, without Pixelforge having refused it.
     *
     * Only allowed while we are sure Pixelforge never received it. After an unanswered
     * attempt we are not, so this changes nothing and returns false.
     */
    public function abandonBeforeSubmission(string $id, string $errorCode, string $errorMessage): bool
    {
        return $this->closeUnsubmitted(
            $this->unsubmitted($id)->whereNull('submission_uncertain_at'),
            $errorCode,
            $errorMessage,
        );
    }

    /**
     * Note that a generation was looked at, so it waits its turn before the next poll
     * instead of staying at the front of the line.
     */
    public function markPolled(string $providerId): void
    {
        Generation::query()->where('provider_id', $providerId)->update(['synced_at' => now()]);
    }

    /**
     * Generations Pixelforge is working on that we haven't heard about for a while.
     *
     * @return list<string> Pixelforge generation ids.
     */
    public function providerIdsToPoll(int $silentForSeconds, int $limit): array
    {
        $silentSince = now()->subSeconds($silentForSeconds);

        $providerIds = Generation::query()
            ->whereNotNull('provider_id')
            ->whereIn('status', GenerationStatus::inFlightValues())
            ->where(fn (Builder $query) => $query->whereNull('synced_at')->orWhere('synced_at', '<=', $silentSince))
            ->oldest('synced_at')
            ->limit($limit)
            ->pluck('provider_id');

        return array_values(array_map(strval(...), $providerIds->all()));
    }

    /**
     * Generations that were never accepted by Pixelforge and have waited too long.
     *
     * @return list<string> Our own generation ids.
     */
    public function idsNeverSubmitted(int $olderThanMinutes): array
    {
        $ids = $this->unsubmitted()
            ->whereNull('submission_uncertain_at')
            ->where('created_at', '<=', now()->subMinutes($olderThanMinutes))
            ->pluck('id');

        return array_values(array_map(strval(...), $ids->all()));
    }

    /**
     * The generations waiting for a slot at Pixelforge, the longest-waiting first.
     *
     * Those with an unanswered submission are not in this line: they may already be
     * running at Pixelforge, and are settled separately.
     *
     * @return list<string> Our own generation ids.
     */
    public function idsNextInLine(int $limit): array
    {
        $ids = $this->unsubmitted()
            ->whereNull('submission_uncertain_at')
            ->oldest()
            ->oldest('id')
            ->limit($limit)
            ->pluck('id');

        return array_values(array_map(strval(...), $ids->all()));
    }

    /**
     * Generations whose submission got no clear answer and whose submit job has ended:
     * we still have to find out from Pixelforge whether they exist.
     *
     * @return list<string> Our own generation ids, the longest untouched first.
     */
    public function idsWithUncertainSubmission(int $olderThanMinutes, int $limit): array
    {
        $ids = $this->unsubmitted()
            ->whereNotNull('submission_uncertain_at')
            ->where('created_at', '<=', now()->subMinutes($olderThanMinutes))
            ->oldest('updated_at')
            ->limit($limit)
            ->pluck('id');

        return array_values(array_map(strval(...), $ids->all()));
    }

    /**
     * One page of a user's generations, newest first, ready to be shown.
     *
     * @return array{
     *     data: list<array<string, mixed>>,
     *     current_page: int,
     *     last_page: int,
     *     total: int,
     *     has_in_flight: bool,
     * }
     */
    public function pageForUser(int $userId, int $page, int $perPage): array
    {
        $generations = Generation::query()
            ->where('user_id', $userId)
            ->latest()
            ->latest('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'data' => array_values(array_map($this->present(...), $generations->items())),
            'current_page' => $generations->currentPage(),
            'last_page' => $generations->lastPage(),
            'total' => $generations->total(),
            'has_in_flight' => Generation::query()
                ->where('user_id', $userId)
                ->whereIn('status', GenerationStatus::inFlightValues())
                ->exists(),
        ];
    }

    /**
     * What succeeded generations earned and cost, per UTC day and per user.
     *
     * Grouped by the day Pixelforge completed the generation, because that is the day
     * Pixelforge bills it on, so each day here lines up with a day of GET /v1/usage.
     *
     * @return list<array{date: string, user_id: int|null, generations: int, spend_nanos: int, provider_cost_nanos: int}> user_id is null for deleted accounts.
     */
    public function dailyTotalsByUser(string $startDate, string $endDate): array
    {
        $rows = DB::table('generations')
            ->where('status', GenerationStatus::Succeeded->value)
            ->whereBetween('completed_at', [$startDate.' 00:00:00', $endDate.' 23:59:59'])
            ->selectRaw('DATE(completed_at) as day, user_id, COUNT(*) as generations, SUM(price_nanos) as spend_nanos, SUM(provider_cost_nanos) as provider_cost_nanos')
            ->groupByRaw('DATE(completed_at), user_id')
            ->orderByDesc('day')
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            $row = (array) $row;

            $totals[] = [
                'date' => (string) $row['day'],
                'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
                'generations' => (int) $row['generations'],
                'spend_nanos' => (int) $row['spend_nanos'],
                'provider_cost_nanos' => (int) $row['provider_cost_nanos'],
            ];
        }

        return $totals;
    }

    /**
     * Generations still queued on our side that Pixelforge has not told us about.
     *
     * @return Builder<Generation>
     */
    private function unsubmitted(?string $id = null): Builder
    {
        return Generation::query()
            ->when($id !== null, fn (Builder $query) => $query->whereKey($id))
            ->whereNull('provider_id')
            ->where('status', GenerationStatus::Queued->value);
    }

    /**
     * A single conditional update, so it can never overwrite a generation that Pixelforge
     * has picked up in the meantime.
     *
     * @param  Builder<Generation>  $unsubmitted
     */
    private function closeUnsubmitted(Builder $unsubmitted, string $errorCode, string $errorMessage): bool
    {
        return $unsubmitted->update([
            'status' => GenerationStatus::Failed->value,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
            'provider_cost_nanos' => 0,
            'price_nanos' => 0,
            'completed_at' => now(),
            'updated_at' => now(),
        ]) === 1;
    }

    /**
     * Find our generation for a Pixelforge one, and lock it.
     *
     * We look it up by our own id first (sent to Pixelforge as metadata), because a
     * webhook can arrive before the create call has returned Pixelforge's id to us.
     */
    private function lockMatching(ProviderGeneration $provider): ?Generation
    {
        return Generation::query()
            ->where(function (Builder $query) use ($provider): void {
                $query->where('provider_id', $provider->id);

                if ($provider->localId !== null) {
                    $query->orWhere(fn (Builder $query) => $query->whereKey($provider->localId)->whereNull('provider_id'));
                }
            })
            ->lockForUpdate()
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Generation $generation): array
    {
        $imageExpired = $generation->image_url_expires_at?->isPast() ?? false;

        return [
            'id' => $generation->id,
            'status' => $generation->status,
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'reference_images' => $this->referenceImages($generation),
            'estimated_price_nanos' => $generation->estimated_price_nanos,
            'max_price_nanos' => $generation->max_price_nanos,
            'price_nanos' => $generation->price_nanos,
            'tokens' => $generation->output_tokens === null ? null : [
                'input_text' => $generation->input_text_tokens,
                'input_image' => $generation->input_image_tokens,
                'output' => $generation->output_tokens,
                'reasoning' => $generation->reasoning_tokens,
            ],
            'image_url' => $imageExpired ? null : $generation->image_url,
            'image_expired' => $imageExpired,
            'error_code' => $generation->error_code,
            'error_message' => $generation->error_message,
            'waiting_for_provider' => $generation->provider_id === null,
            'created_at' => $generation->created_at?->toIso8601String(),
            'completed_at' => $generation->completed_at?->toIso8601String(),
        ];
    }

    /**
     * @return list<string>
     */
    private function referenceImages(Generation $generation): array
    {
        $urls = $generation->getAttribute('reference_images');

        return array_values(array_filter(is_array($urls) ? $urls : [], is_string(...)));
    }
}
