<?php

namespace Tests\Feature\Generations;

use App\Models\CreditLedgerEntry;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_succeeded_event_records_the_actual_cost_and_charges_the_user_once(): void
    {
        $user = User::factory()->create();
        $this->giveCredits($user, 5);
        $generation = $this->createGeneration($user, ['provider_id' => 'gen_1']);

        $this->deliverWebhook($this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded')))
            ->assertNoContent();

        $generation->refresh();

        $this->assertSame('succeeded', $generation->status);
        $this->assertSame(self::SUCCEEDED_COST_NANOS, $generation->provider_cost_nanos);
        $this->assertSame(self::SUCCEEDED_PRICE_NANOS, $generation->price_nanos);
        $this->assertSame([12, 765, 6450, 3184], [
            $generation->input_text_tokens,
            $generation->input_image_tokens,
            $generation->output_tokens,
            $generation->reasoning_tokens,
        ]);
        $this->assertNotNull($generation->image_url);
        $this->assertSame('2026-11-04 14:03:29', $generation->completed_at?->format('Y-m-d H:i:s'));

        $this->assertSame(1, CreditLedgerEntry::query()->where('type', 'generation_charge')->count());
        $this->assertSame(5_000_000_000 - self::SUCCEEDED_PRICE_NANOS, $this->balanceNanos($user));
    }

    public function test_the_same_event_delivered_twice_is_recorded_and_charged_once(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user, ['provider_id' => 'gen_1']);
        $event = $this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded'));

        $this->deliverWebhook($event)->assertNoContent();
        $this->deliverWebhook($event)->assertNoContent();

        $this->assertSame(1, WebhookEvent::query()->count());
        $this->assertSame(1, CreditLedgerEntry::query()->count());
        $this->assertSame(-self::SUCCEEDED_PRICE_NANOS, $this->balanceNanos($user));
    }

    public function test_two_different_events_for_the_same_success_still_charge_once(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user, ['provider_id' => 'gen_1']);
        $succeeded = $this->providerGeneration($generation, 'succeeded');

        $this->deliverWebhook($this->webhookEvent('evt_1', $succeeded))->assertNoContent();
        $this->deliverWebhook($this->webhookEvent('evt_2', $succeeded))->assertNoContent();

        $this->assertSame(2, WebhookEvent::query()->count());
        $this->assertSame(1, CreditLedgerEntry::query()->count());
    }

    public function test_a_late_processing_event_never_moves_a_finished_generation_back(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user, ['provider_id' => 'gen_1']);

        $this->deliverWebhook($this->webhookEvent('evt_2', $this->providerGeneration($generation, 'succeeded')));
        $this->deliverWebhook($this->webhookEvent('evt_1', $this->providerGeneration($generation, 'processing')))
            ->assertNoContent();

        $generation->refresh();

        $this->assertSame('succeeded', $generation->status);
        $this->assertSame(self::SUCCEEDED_PRICE_NANOS, $generation->price_nanos);
        $this->assertSame(1, CreditLedgerEntry::query()->count());
    }

    public function test_a_failed_generation_costs_nothing_and_releases_the_held_credits(): void
    {
        $user = User::factory()->create();
        $this->giveCredits($user, 5);
        $generation = $this->createGeneration($user, ['provider_id' => 'gen_1', 'status' => 'processing']);

        $this->deliverWebhook($this->webhookEvent('evt_1', $this->providerGeneration($generation, 'failed')))
            ->assertNoContent();

        $generation->refresh();

        $this->assertSame('failed', $generation->status);
        $this->assertSame(0, $generation->price_nanos);
        $this->assertSame(0, $generation->provider_cost_nanos);
        $this->assertSame('generation_failed', $generation->error_code);
        $this->assertSame(0, CreditLedgerEntry::query()->where('type', 'generation_charge')->count());

        $this->actingAs($user)->get('/generations')->assertInertia(fn ($page) => $page
            ->where('credits.balance_nanos', 5_000_000_000)
            ->where('credits.reserved_nanos', 0));
    }

    public function test_a_succeeded_event_after_a_failed_one_changes_nothing(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user, ['provider_id' => 'gen_1']);

        $this->deliverWebhook($this->webhookEvent('evt_1', $this->providerGeneration($generation, 'failed')));
        $this->deliverWebhook($this->webhookEvent('evt_2', $this->providerGeneration($generation, 'succeeded')));

        $this->assertSame('failed', $generation->refresh()->status);
        $this->assertSame(0, CreditLedgerEntry::query()->count());
    }

    public function test_an_event_that_arrives_before_the_create_call_returned_is_matched_by_our_own_id(): void
    {
        $user = User::factory()->create();
        // No provider_id yet: we are still waiting for POST /v1/generations to answer.
        $generation = $this->createGeneration($user);

        $this->deliverWebhook($this->webhookEvent('evt_1', $this->providerGeneration($generation, 'processing', ['id' => 'gen_early'])))
            ->assertNoContent();

        $generation->refresh();

        $this->assertSame('gen_early', $generation->provider_id);
        $this->assertSame('processing', $generation->status);
    }

    public function test_a_request_with_a_wrong_signature_is_rejected_and_ignored(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user, ['provider_id' => 'gen_1']);
        $event = $this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded'));

        $this->deliverWebhook($event, secret: 'whsec_someone_else')->assertStatus(400);
        $this->postJson('/webhooks/pixelforge', $event)->assertStatus(400);

        $this->assertSame('queued', $generation->refresh()->status);
        $this->assertSame(0, WebhookEvent::query()->count());
    }

    public function test_a_correctly_signed_but_old_request_is_rejected_as_a_replay(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user, ['provider_id' => 'gen_1']);
        $event = $this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded'));

        $this->deliverWebhook($event, timestamp: time() - 301)->assertStatus(400);

        $this->assertSame('queued', $generation->refresh()->status);
    }

    public function test_nothing_is_accepted_when_no_signing_secret_is_configured(): void
    {
        config(['pixelforge.webhook_secret' => null]);

        $this->deliverWebhook(['id' => 'evt_1', 'type' => 'ping'], secret: '')->assertStatus(400);
    }

    public function test_a_ping_and_an_event_for_an_unknown_generation_are_acknowledged(): void
    {
        $this->deliverWebhook(['id' => 'evt_ping', 'object' => 'event', 'type' => 'ping', 'data' => ['object' => null]])
            ->assertNoContent();

        $this->deliverWebhook([
            'id' => 'evt_other',
            'object' => 'event',
            'type' => 'generation.processing',
            'data' => ['object' => ['id' => 'gen_unknown', 'status' => 'processing', 'metadata' => []]],
        ])->assertNoContent();

        $this->assertSame(2, WebhookEvent::query()->count());
    }

    public function test_an_event_we_fail_to_process_is_not_recorded_so_pixelforge_retries_it(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user, ['provider_id' => 'gen_1']);

        // A succeeded generation without usage can't be priced: better to fail loudly.
        $broken = $this->providerGeneration($generation, 'succeeded', ['usage' => null]);

        $this->deliverWebhook($this->webhookEvent('evt_1', $broken))->assertStatus(500);

        $this->assertSame(0, WebhookEvent::query()->count());
        $this->assertSame('queued', $generation->refresh()->status);

        // The retry, this time complete, goes through.
        $this->deliverWebhook($this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded')))
            ->assertNoContent();

        $this->assertSame('succeeded', $generation->refresh()->status);
    }

    public function test_a_generation_still_running_when_its_account_is_deleted_is_recorded_all_the_same(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user, ['provider_id' => 'gen_1', 'status' => 'processing']);

        $user->delete();

        // Pixelforge bills it whether or not the account still exists.
        $this->deliverWebhook($this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded')))
            ->assertNoContent();

        $generation->refresh();

        $this->assertNull($generation->user_id);
        $this->assertSame('succeeded', $generation->status);
        $this->assertSame(self::SUCCEEDED_COST_NANOS, $generation->provider_cost_nanos);
        $this->assertDatabaseHas('credit_ledger_entries', [
            'generation_id' => $generation->id,
            'user_id' => null,
            'amount_nanos' => -self::SUCCEEDED_PRICE_NANOS,
        ]);
    }
}
