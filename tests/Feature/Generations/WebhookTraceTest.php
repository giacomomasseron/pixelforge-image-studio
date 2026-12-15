<?php

namespace Tests\Feature\Generations;

use App\Models\User;
use Filo\Testing\FiloAssertions;
use Filo\Testing\Recorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The same guarantees as WebhookTest, checked from the inside: instead of looking at
 * what ended up in the database, filo traces which of our methods actually ran.
 *
 * Needs the tracer: `FILO_ENABLED=1 php artisan test`. Skipped otherwise.
 */
class WebhookTraceTest extends TestCase
{
    use FiloAssertions, RefreshDatabase;

    private const CHARGE = 'App\Repositories\CreditLedgerRepository::chargeForGeneration';

    private const APPLY_STATE = 'App\Repositories\GenerationRepository::applyProviderState';

    protected function setUp(): void
    {
        parent::setUp();

        if (! Recorder::enabled()) {
            $this->markTestSkipped('Run with FILO_ENABLED=1 to trace method calls.');
        }
    }

    public function test_a_succeeded_event_charges_exactly_once(): void
    {
        $generation = $this->createGeneration(User::factory()->create(), ['provider_id' => 'gen_1']);
        $event = $this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded'));

        $this->assertCallCount(self::CHARGE, atLeast: 1, atMost: 1, callable: fn () => $this->deliverWebhook($event));
    }

    public function test_a_redelivered_event_stops_before_touching_the_generation_or_the_ledger(): void
    {
        $generation = $this->createGeneration(User::factory()->create(), ['provider_id' => 'gen_1']);
        $event = $this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded'));

        $this->deliverWebhook($event);

        $trace = $this->assertNoCalls(self::CHARGE, fn () => $this->deliverWebhook($event));
        $this->assertTraceCallCount($trace, self::APPLY_STATE, atMost: 0);
    }

    public function test_a_late_processing_event_never_reaches_the_ledger(): void
    {
        $generation = $this->createGeneration(User::factory()->create(), ['provider_id' => 'gen_1']);

        $this->deliverWebhook($this->webhookEvent('evt_2', $this->providerGeneration($generation, 'succeeded')));

        $this->assertNoCalls(self::CHARGE, fn () => $this->deliverWebhook(
            $this->webhookEvent('evt_1', $this->providerGeneration($generation, 'processing')),
        ));
    }

    public function test_an_unsigned_request_is_turned_away_before_any_repository_runs(): void
    {
        $this->assertNoCalls('App\Repositories\*', fn () => $this->postJson('/webhooks/pixelforge', ['id' => 'evt_1']));
    }

    public function test_a_webhook_is_answered_well_within_pixelforges_ten_second_limit(): void
    {
        $generation = $this->createGeneration(User::factory()->create(), ['provider_id' => 'gen_1']);
        $event = $this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded'));

        $this->assertRunsUnder(1000, fn () => $this->deliverWebhook($event));
    }
}
