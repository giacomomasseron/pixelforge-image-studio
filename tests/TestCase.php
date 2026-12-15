<?php

namespace Tests;

use App\Models\CreditLedgerEntry;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected const WEBHOOK_SECRET = 'whsec_test';

    protected function setUp(): void
    {
        parent::setUp();

        // No test may reach the real Pixelforge by accident.
        Http::preventStrayRequests();

        config([
            'pixelforge.base_url' => 'https://pixelforge.test/v1',
            'pixelforge.api_key' => 'pf_test',
            'pixelforge.webhook_secret' => self::WEBHOOK_SECRET,
            'credits.markup_bps' => 2500,
            'credits.welcome_bonus_dollars' => 0,
        ]);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    /**
     * The pricing published in Pixelforge's documentation.
     *
     * @return array<string, mixed>
     */
    protected function pixelforgePricing(): array
    {
        return [
            'object' => 'pricing',
            'currency' => 'usd',
            'unit' => 'per_1m_tokens',
            'rates' => $this->pixelforgeRates(),
            'tokens' => [
                'characters_per_text_token' => 4,
                'text_token_variance' => 0.15,
                'per_reference_image' => 765,
                'output' => [
                    'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
                    'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
                    'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
                ],
                'reasoning' => [
                    'low' => ['min' => 0, 'max' => 500],
                    'medium' => ['min' => 200, 'max' => 2000],
                    'high' => ['min' => 1000, 'max' => 8000],
                ],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function pixelforgeRates(): array
    {
        return [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ];
    }

    /**
     * A generation object as Pixelforge returns it, for one of our generations.
     *
     * A succeeded one uses 12 + 765 + 6,450 + 3,184 tokens, the example from the docs:
     * it costs Pixelforge's $0.305510 and, with the 25% markup, the user $0.3818875.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function providerGeneration(Generation $generation, string $status, array $overrides = []): array
    {
        $succeeded = $status === 'succeeded';
        $failed = $status === 'failed';

        return [
            'id' => $generation->provider_id ?? 'gen_'.$generation->id,
            'object' => 'generation',
            'status' => $status,
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'reference_images' => [],
            'metadata' => ['generation_id' => $generation->id],
            'image_url' => $succeeded ? 'https://pixelforge.test/images/'.$generation->id.'.png' : null,
            'image_url_expires_at' => $succeeded ? '2026-11-05T14:03:29Z' : null,
            'usage' => $succeeded ? [
                'input_text_tokens' => 12,
                'input_image_tokens' => 765,
                'output_tokens' => 6450,
                'reasoning_tokens' => 3184,
                'total_tokens' => 10411,
            ] : null,
            'rates' => $this->pixelforgeRates(),
            'error' => $failed ? ['code' => 'generation_failed', 'message' => 'The model could not produce an image.'] : null,
            'created_at' => '2026-11-04T14:03:11Z',
            'started_at' => $status === 'queued' ? null : '2026-11-04T14:03:13Z',
            'completed_at' => $succeeded || $failed ? '2026-11-04T14:03:29Z' : null,
            ...$overrides,
        ];
    }

    protected const SUCCEEDED_COST_NANOS = 305_510_000;

    protected const SUCCEEDED_PRICE_NANOS = 381_887_500;

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function createGeneration(User $user, array $attributes = []): Generation
    {
        $generation = new Generation;

        $generation->forceFill([
            'user_id' => $user->id,
            'status' => 'queued',
            'prompt' => 'A lighthouse on a cliff at dawn',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => [],
            'markup_bps' => 2500,
            'estimated_price_nanos' => 400_000_000,
            'max_price_nanos' => 500_000_000,
            ...$attributes,
        ])->save();

        return $generation;
    }

    protected function giveCredits(User $user, int $dollars): void
    {
        CreditLedgerEntry::query()->create([
            'user_id' => $user->id,
            'type' => 'purchase',
            'amount_nanos' => $dollars * 1_000_000_000,
        ]);
    }

    protected function balanceNanos(User $user): int
    {
        return (int) CreditLedgerEntry::query()->where('user_id', $user->id)->sum('amount_nanos');
    }

    /**
     * Deliver a webhook the way Pixelforge does: the raw JSON body, signed with the secret.
     *
     * @param  array<string, mixed>  $event
     */
    protected function deliverWebhook(array $event, ?string $secret = null, ?int $timestamp = null): TestResponse
    {
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp ??= time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret ?? self::WEBHOOK_SECRET);

        return $this->call('POST', '/webhooks/pixelforge', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], content: $payload);
    }

    /**
     * @param  array<string, mixed>  $providerGeneration
     * @return array<string, mixed>
     */
    protected function webhookEvent(string $eventId, array $providerGeneration): array
    {
        return [
            'id' => $eventId,
            'object' => 'event',
            'type' => 'generation.'.$providerGeneration['status'],
            'created_at' => '2026-11-04T14:03:29Z',
            'data' => ['object' => $providerGeneration],
        ];
    }
}
