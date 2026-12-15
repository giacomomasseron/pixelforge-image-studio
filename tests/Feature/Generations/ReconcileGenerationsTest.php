<?php

namespace Tests\Feature\Generations;

use App\Jobs\SubmitGenerationJob;
use App\Models\CreditLedgerEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Polling: what saves us when a webhook never arrives.
 */
class ReconcileGenerationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_generation_whose_webhook_was_lost_is_polled_and_charged(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user, [
            'provider_id' => 'gen_1',
            'status' => 'processing',
            'synced_at' => now()->subMinutes(2),
        ]);

        Http::fake(['pixelforge.test/v1/generations/gen_1' => Http::response($this->providerGeneration($generation, 'succeeded'))]);

        $this->artisan('generations:reconcile')->assertSuccessful();

        $generation->refresh();

        $this->assertSame('succeeded', $generation->status);
        $this->assertSame(self::SUCCEEDED_PRICE_NANOS, $generation->price_nanos);
        $this->assertSame(-self::SUCCEEDED_PRICE_NANOS, $this->balanceNanos($user));

        // Polling again, or the webhook turning up late after all, charges nothing more.
        $this->artisan('generations:reconcile')->assertSuccessful();
        $this->deliverWebhook($this->webhookEvent('evt_late', $this->providerGeneration($generation, 'succeeded')));

        $this->assertSame(1, CreditLedgerEntry::query()->count());
        Http::assertSentCount(1);
    }

    public function test_generations_we_heard_about_recently_are_left_alone(): void
    {
        Http::fake();

        $this->createGeneration(User::factory()->create(), [
            'provider_id' => 'gen_1',
            'status' => 'processing',
            'synced_at' => now()->subSeconds(10),
        ]);

        $this->artisan('generations:reconcile')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_a_still_running_generation_is_polled_again_only_after_another_wait(): void
    {
        $generation = $this->createGeneration(User::factory()->create(), [
            'provider_id' => 'gen_1',
            'status' => 'processing',
            'synced_at' => now()->subMinutes(2),
        ]);

        Http::fake(['pixelforge.test/v1/generations/gen_1' => Http::response($this->providerGeneration($generation, 'processing'))]);

        $this->artisan('generations:reconcile');
        $this->artisan('generations:reconcile');

        Http::assertSentCount(1);
        $this->assertSame('processing', $generation->refresh()->status);
    }

    public function test_a_generation_that_waited_too_long_for_a_slot_is_closed_for_free(): void
    {
        Queue::fake();
        Http::fake();

        $stuck = $this->createGeneration(User::factory()->create());
        $stuck->forceFill(['created_at' => now()->subMinutes(config('pixelforge.submit_deadline_minutes') + 1)])->save();

        $fresh = $this->createGeneration(User::factory()->create());

        $this->artisan('generations:reconcile')->assertSuccessful();

        $this->assertSame('failed', $stuck->refresh()->status);
        $this->assertSame('submission_timeout', $stuck->error_code);
        $this->assertSame(0, $stuck->price_nanos);
        $this->assertSame('queued', $fresh->refresh()->status);
    }

    public function test_a_waiting_generation_nobody_started_is_started_by_the_next_run(): void
    {
        Queue::fake();
        Http::fake();

        // A slot is free, but the moment it freed was missed (a lost job, a restart).
        $waiting = $this->createGeneration(User::factory()->create());

        $this->artisan('generations:reconcile')->assertSuccessful();

        Queue::assertPushed(SubmitGenerationJob::class, fn (SubmitGenerationJob $job) => $job->generationId === $waiting->id);
    }

    public function test_a_generation_that_cannot_be_polled_does_not_hold_up_the_others(): void
    {
        $user = User::factory()->create();

        $running = fn (string $providerId, int $silentForMinutes) => $this->createGeneration($user, [
            'provider_id' => $providerId,
            'status' => 'processing',
            'synced_at' => now()->subMinutes($silentForMinutes),
        ]);

        $unknown = $running('gen_unknown', 10);
        $unreadable = $running('gen_unreadable', 9);
        $fine = $running('gen_fine', 8);

        Http::fake([
            'pixelforge.test/v1/generations/gen_unknown' => Http::response(
                ['error' => ['type' => 'invalid_request_error', 'code' => 'not_found', 'message' => 'No such generation.']],
                404,
            ),
            'pixelforge.test/v1/generations/gen_unreadable' => Http::response(['id' => 'gen_unreadable', 'status' => 'nonsense']),
            'pixelforge.test/v1/generations/gen_fine' => Http::response($this->providerGeneration($fine, 'succeeded')),
        ]);

        $this->artisan('generations:reconcile')->assertSuccessful();

        $this->assertSame('succeeded', $fine->refresh()->status);
        $this->assertSame('processing', $unknown->refresh()->status);
        $this->assertSame('processing', $unreadable->refresh()->status);

        // The two that failed wait their turn again instead of being first in every run.
        $this->artisan('generations:reconcile')->assertSuccessful();

        Http::assertSentCount(3);
    }

    public function test_an_unanswered_submission_is_sent_again_until_pixelforge_settles_it(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user, ['submission_uncertain_at' => now()->subMinutes(29)]);
        $generation->forceFill(['created_at' => now()->subMinutes(30)])->save();

        // Pixelforge had accepted it all along: the same Idempotency-Key returns it.
        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            $this->providerGeneration($generation, 'succeeded', ['id' => 'gen_found']),
            202,
            ['Idempotent-Replayed' => 'true'],
        )]);

        $this->artisan('generations:reconcile')->assertSuccessful();

        $generation->refresh();

        $this->assertSame('succeeded', $generation->status);
        $this->assertSame('gen_found', $generation->provider_id);
        $this->assertSame(-self::SUCCEEDED_PRICE_NANOS, $this->balanceNanos($user));
        Http::assertSent(fn ($request) => $request->hasHeader('Idempotency-Key', $generation->id));
    }

    public function test_an_unanswered_submission_stays_open_while_pixelforge_cannot_be_reached(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::failedConnection()]);

        $generation = $this->createGeneration(User::factory()->create(), ['submission_uncertain_at' => now()->subMinutes(29)]);
        $generation->forceFill(['created_at' => now()->subMinutes(30)])->save();

        $this->artisan('generations:reconcile')->assertSuccessful();

        $this->assertSame('queued', $generation->refresh()->status);
        $this->assertNull($generation->price_nanos);
    }
}
