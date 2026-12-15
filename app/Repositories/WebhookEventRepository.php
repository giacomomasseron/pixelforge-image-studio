<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\WebhookEvent;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\RepositoryInterface;

final class WebhookEventRepository implements RepositoryInterface
{
    /**
     * Record an event, unless we already have it.
     *
     * The insert relies on the unique index on event_id, so when the same event is
     * delivered twice (even at the very same moment) exactly one call returns true.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function recordOnce(string $eventId, string $type, ?string $providerGenerationId, array $payload): bool
    {
        $inserted = WebhookEvent::query()->insertOrIgnore([
            'event_id' => $eventId,
            'type' => $type,
            'provider_generation_id' => $providerGenerationId,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $inserted === 1;
    }
}
