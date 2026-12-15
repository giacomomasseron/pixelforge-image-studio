<?php

namespace Tests\Feature\Generations;

use App\Jobs\SubmitGenerationJob;
use App\Models\CreditLedgerEntry;
use App\Models\User;
use App\Repositories\GenerationRepository;
use App\UseCases\AbandonGenerationUseCase;
use App\UseCases\SubmitGenerationUseCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * How we cope with Pixelforge refusing a generation.
 */
class SubmitGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_overloaded_pixelforge_is_retried_with_a_growing_delay_then_given_up_on(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            ['error' => ['type' => 'api_error', 'code' => 'overloaded', 'message' => 'Overloaded.']],
            503,
            ['Retry-After' => '2'],
        )]);

        $generation = $this->createGeneration(User::factory()->create());
        $submit = fn () => app(SubmitGenerationUseCase::class)->run($generation->id);

        // Four retries, each waiting longer than the last...
        $this->assertSame([2, 4, 8, 16], [$submit(), $submit(), $submit(), $submit()]);
        $this->assertSame('queued', $generation->refresh()->status);

        // ...and the fifth refusal is the last: the generation fails, for free.
        $this->assertNull($submit());

        $generation->refresh();

        $this->assertSame('failed', $generation->status);
        $this->assertSame('overloaded', $generation->error_code);
        $this->assertSame(0, $generation->price_nanos);
        $this->assertSame(0, CreditLedgerEntry::query()->count());
        Http::assertSentCount(5);

        // Once failed, it is never sent again.
        $this->assertNull($submit());
        Http::assertSentCount(5);
    }

    public function test_the_wait_pixelforge_asks_for_is_respected(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            ['error' => ['type' => 'rate_limit_error', 'code' => 'rate_limit_exceeded', 'message' => 'Slow down.']],
            429,
            ['Retry-After' => '37'],
        )]);

        $generation = $this->createGeneration(User::factory()->create());

        $this->assertSame(37, app(SubmitGenerationUseCase::class)->run($generation->id));
    }

    public function test_a_rejected_prompt_fails_at_once_and_costs_nothing(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            ['error' => ['type' => 'invalid_request_error', 'code' => 'content_policy_violation', 'message' => 'Rejected.']],
            400,
        )]);

        $user = User::factory()->create();
        $generation = $this->createGeneration($user);

        $this->assertNull(app(SubmitGenerationUseCase::class)->run($generation->id));

        $generation->refresh();

        $this->assertSame('failed', $generation->status);
        $this->assertSame('content_policy_violation', $generation->error_code);
        $this->assertSame(0, $generation->price_nanos);
        $this->assertSame(0, $this->balanceNanos($user));
        Http::assertSentCount(1);
    }

    public function test_a_spent_daily_quota_is_not_retried(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            ['error' => ['type' => 'rate_limit_error', 'code' => 'daily_limit_exceeded', 'message' => 'Quota used up.']],
            429,
        )]);

        $generation = $this->createGeneration(User::factory()->create());

        $this->assertNull(app(SubmitGenerationUseCase::class)->run($generation->id));
        $this->assertSame('failed', $generation->refresh()->status);
    }

    public function test_it_waits_for_a_free_slot_without_calling_pixelforge(): void
    {
        Http::fake();

        $user = User::factory()->create();

        foreach (['gen_1', 'gen_2', 'gen_3'] as $providerId) {
            $this->createGeneration($user, ['provider_id' => $providerId, 'status' => 'processing']);
        }

        $waiting = $this->createGeneration($user);

        // Nothing to do for now, and nothing to try again later: it is started when a slot frees.
        $this->assertNull(app(SubmitGenerationUseCase::class)->run($waiting->id));

        $waiting->refresh();

        $this->assertSame('queued', $waiting->status);
        $this->assertSame(0, $waiting->submit_attempts);
        Http::assertNothingSent();
    }

    public function test_a_finished_generation_gives_its_slot_to_whoever_waited_longest(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        $running = array_map(
            fn (string $providerId) => $this->createGeneration($user, ['provider_id' => $providerId, 'status' => 'processing']),
            ['gen_1', 'gen_2', 'gen_3'],
        );

        $first = $this->createGeneration($user);
        $second = $this->createGeneration($user);
        $first->forceFill(['created_at' => now()->subMinutes(2)])->save();
        $second->forceFill(['created_at' => now()->subMinute()])->save();

        // Still running: no slot, so nobody is started.
        $this->deliverWebhook($this->webhookEvent('evt_1', $this->providerGeneration($running[0], 'processing')));
        Queue::assertNothingPushed();

        // One finishes (a failure frees a slot just as well): one slot, for the oldest.
        $this->deliverWebhook($this->webhookEvent('evt_2', $this->providerGeneration($running[0], 'failed')));

        Queue::assertPushed(SubmitGenerationJob::class, 1);
        Queue::assertPushed(SubmitGenerationJob::class, fn (SubmitGenerationJob $job) => $job->generationId === $first->id);
    }

    public function test_a_refused_generation_lets_the_next_in_line_have_its_turn(): void
    {
        Queue::fake();

        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            ['error' => ['type' => 'invalid_request_error', 'code' => 'content_policy_violation', 'message' => 'Rejected.']],
            400,
        )]);

        $user = User::factory()->create();
        $refused = $this->createGeneration($user);
        $next = $this->createGeneration($user);

        app(SubmitGenerationUseCase::class)->run($refused->id);

        Queue::assertPushed(SubmitGenerationJob::class, fn (SubmitGenerationJob $job) => $job->generationId === $next->id);
    }

    public function test_a_generation_is_never_queued_for_submission_twice_at_once(): void
    {
        config(['queue.default' => 'database']);

        $generation = $this->createGeneration(User::factory()->create());

        SubmitGenerationJob::dispatch($generation->id);
        SubmitGenerationJob::dispatch($generation->id);

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_concurrency_refusal_from_pixelforge_is_a_wait_not_a_failed_attempt(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            ['error' => ['type' => 'rate_limit_error', 'code' => 'concurrency_limit_exceeded', 'message' => 'Busy.']],
            429,
            ['Retry-After' => '5'],
        )]);

        $generation = $this->createGeneration(User::factory()->create());

        $this->assertSame(5, app(SubmitGenerationUseCase::class)->run($generation->id));
        $this->assertSame(0, $generation->refresh()->submit_attempts);
        $this->assertSame('queued', $generation->status);
    }

    public function test_an_unanswered_request_is_never_given_up_on_because_pixelforge_may_have_accepted_it(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::failedConnection()]);

        $user = User::factory()->create();
        $generation = $this->createGeneration($user);
        $submit = fn () => app(SubmitGenerationUseCase::class)->run($generation->id);

        // Well past the five attempts a refused generation gets, waiting a minute at most.
        $this->assertSame([2, 4, 8, 16, 32, 60, 60], [$submit(), $submit(), $submit(), $submit(), $submit(), $submit(), $submit()]);

        $generation->refresh();

        $this->assertSame('queued', $generation->status);
        $this->assertNotNull($generation->submission_uncertain_at);

        // Nor is it closed when its deadline passes, and its credits stay held.
        $this->assertFalse(app(AbandonGenerationUseCase::class)->run($generation->id));
        $this->assertSame('queued', $generation->refresh()->status);
        $this->assertSame($generation->max_price_nanos, app(GenerationRepository::class)->reservedNanos($user->id));
    }

    public function test_refusals_after_an_unanswered_request_keep_it_open_until_pixelforge_returns_the_generation(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user);

        $overloaded = ['error' => ['type' => 'api_error', 'code' => 'overloaded', 'message' => 'Overloaded.']];

        // The first request is accepted but its response is lost. Pixelforge then sheds
        // load for longer than we would normally keep trying, and finally answers.
        Http::fakeSequence('pixelforge.test/v1/generations')
            ->pushFailedConnection()
            ->push($overloaded, 503)
            ->push($overloaded, 503)
            ->push($overloaded, 503)
            ->push($overloaded, 503)
            ->push($overloaded, 503)
            ->push($this->providerGeneration($generation, 'succeeded', ['id' => 'gen_1']), 202, ['Idempotent-Replayed' => 'true']);

        $submit = fn () => app(SubmitGenerationUseCase::class)->run($generation->id);

        foreach (range(1, 6) as $attempt) {
            $this->assertIsInt($submit());
            $this->assertSame('queued', $generation->refresh()->status);
        }

        $this->assertNull($submit());

        $generation->refresh();

        $this->assertSame('succeeded', $generation->status);
        $this->assertSame('gen_1', $generation->provider_id);
        $this->assertSame(-self::SUCCEEDED_PRICE_NANOS, $this->balanceNanos($user));
        $this->assertSame(1, CreditLedgerEntry::query()->count());
    }

    public function test_a_final_rejection_settles_an_unanswered_request_for_free(): void
    {
        // Had the unanswered request gone through, the same Idempotency-Key would have
        // returned that generation. A rejection means it never existed.
        Http::fakeSequence('pixelforge.test/v1/generations')
            ->pushFailedConnection()
            ->push(['error' => ['type' => 'invalid_request_error', 'code' => 'content_policy_violation', 'message' => 'Rejected.']], 400);

        $generation = $this->createGeneration(User::factory()->create());
        $submit = fn () => app(SubmitGenerationUseCase::class)->run($generation->id);

        $this->assertSame(2, $submit());
        $this->assertNull($submit());

        $generation->refresh();

        $this->assertSame('failed', $generation->status);
        $this->assertSame('content_policy_violation', $generation->error_code);
        $this->assertSame(0, $generation->price_nanos);
    }

    public function test_a_generation_pixelforge_accepted_but_we_could_not_record_is_not_closed(): void
    {
        // Accepted, but the answer is not something we can read.
        Http::fake(['pixelforge.test/v1/generations' => Http::response(['id' => 'gen_1', 'object' => 'generation', 'status' => 'nonsense'], 202)]);

        $generation = $this->createGeneration(User::factory()->create());

        $thrown = false;

        try {
            app(SubmitGenerationUseCase::class)->run($generation->id);
        } catch (InvalidArgumentException) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'An unreadable generation must not be accepted silently.');
        $this->assertNotNull($generation->refresh()->submission_uncertain_at);
        $this->assertFalse(app(AbandonGenerationUseCase::class)->run($generation->id));
        $this->assertSame('queued', $generation->refresh()->status);
    }

    public function test_an_idempotent_replay_that_already_finished_is_settled_straight_away(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user);

        // Our first request timed out, but Pixelforge had accepted it. By the time we
        // retry with the same Idempotency-Key, the generation has already succeeded.
        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            $this->providerGeneration($generation, 'succeeded', ['id' => 'gen_replayed']),
            202,
            ['Idempotent-Replayed' => 'true'],
        )]);

        $this->assertNull(app(SubmitGenerationUseCase::class)->run($generation->id));

        $generation->refresh();

        $this->assertSame('succeeded', $generation->status);
        $this->assertSame('gen_replayed', $generation->provider_id);
        $this->assertSame(-self::SUCCEEDED_PRICE_NANOS, $this->balanceNanos($user));
    }

    public function test_a_refused_job_goes_back_on_the_queue_to_run_again_later(): void
    {
        config(['queue.default' => 'database']);

        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            ['error' => ['type' => 'api_error', 'code' => 'overloaded', 'message' => 'Overloaded.']],
            503,
            ['Retry-After' => '2'],
        )]);

        $generation = $this->createGeneration(User::factory()->create());

        SubmitGenerationJob::dispatch($generation->id);
        $this->artisan('queue:work', ['--once' => true]);

        // Not deleted and not failed: released, to be picked up again in two seconds.
        $job = DB::table('jobs')->sole();

        $this->assertSame(1, $job->attempts);
        $this->assertGreaterThan(now()->getTimestamp(), $job->available_at);
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame('queued', $generation->refresh()->status);
    }

    public function test_a_job_still_waiting_at_its_deadline_fails_the_generation_for_free(): void
    {
        config(['queue.default' => 'database']);
        Http::fake();

        $user = User::factory()->create();
        $generation = $this->createGeneration($user);

        SubmitGenerationJob::dispatch($generation->id);

        $this->travel(config('pixelforge.submit_deadline_minutes') + 1)->minutes();
        $this->artisan('queue:work', ['--once' => true]);

        $generation->refresh();

        $this->assertSame('failed', $generation->status);
        $this->assertSame('submission_timeout', $generation->error_code);
        $this->assertSame(0, $generation->price_nanos);
        $this->assertSame(0, DB::table('jobs')->count());
        Http::assertNothingSent();
    }

    public function test_a_generation_that_never_got_a_slot_is_abandoned_for_free(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user);

        $this->assertTrue(app(AbandonGenerationUseCase::class)->run($generation->id));

        $generation->refresh();

        $this->assertSame('failed', $generation->status);
        $this->assertSame('submission_timeout', $generation->error_code);
        $this->assertSame(0, $generation->price_nanos);
    }

    public function test_a_generation_pixelforge_already_accepted_is_never_abandoned(): void
    {
        $generation = $this->createGeneration(User::factory()->create(), ['provider_id' => 'gen_1']);

        $this->assertFalse(app(AbandonGenerationUseCase::class)->run($generation->id));
        $this->assertSame('queued', $generation->refresh()->status);
    }

    public function test_what_pixelforge_reports_wins_over_a_generation_we_had_given_up_on(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user);

        // We stopped waiting and closed it, but Pixelforge had accepted it and bills it.
        app(AbandonGenerationUseCase::class)->run($generation->id);

        $this->deliverWebhook($this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded', ['id' => 'gen_late'])))
            ->assertNoContent();

        $generation->refresh();

        $this->assertSame('succeeded', $generation->status);
        $this->assertNull($generation->error_code);
        $this->assertSame(self::SUCCEEDED_COST_NANOS, $generation->provider_cost_nanos);
        $this->assertSame(-self::SUCCEEDED_PRICE_NANOS, $this->balanceNanos($user));
    }
}
