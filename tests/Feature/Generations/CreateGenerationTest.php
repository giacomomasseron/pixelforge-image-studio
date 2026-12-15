<?php

namespace Tests\Feature\Generations;

use App\Jobs\SubmitGenerationJob;
use App\Models\CreditLedgerEntry;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CreateGenerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pixelforgePricing())]);
    }

    public function test_guests_cannot_generate(): void
    {
        $this->get('/generations')->assertRedirect(route('login'));
        $this->post('/generations')->assertRedirect(route('login'));
    }

    public function test_the_estimate_shows_what_a_generation_will_cost_before_submitting(): void
    {
        $user = User::factory()->create();
        $this->giveCredits($user, 1);

        $this->actingAs($user)->postJson('/generations/estimate', [
            'prompt' => str_repeat('a', 400),
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_image_count' => 2,
        ])->assertOk()->assertJson([
            'estimated_price_nanos' => 412_562_500,
            'min_price_nanos' => 357_781_250,
            'max_price_nanos' => 467_343_750,
            'tokens' => ['input_text' => ['expected' => 100], 'input_image' => 1530, 'output' => 6450],
        ]);
    }

    public function test_the_prompt_is_priced_by_characters_not_bytes(): void
    {
        $user = User::factory()->create();

        // 8 characters, 32 bytes: 2 text tokens.
        $this->actingAs($user)->postJson('/generations/estimate', [
            'prompt' => '🎨🎨🎨🎨🎨🎨🎨🎨',
            'size' => '1024x1024',
            'quality' => 'low',
            'reference_image_count' => 0,
        ])->assertOk()->assertJsonPath('tokens.input_text.expected', 2);
    }

    public function test_the_estimate_says_so_when_pricing_is_unavailable(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(['error' => ['code' => 'overloaded']], 503)]);

        $this->actingAs(User::factory()->create())->postJson('/generations/estimate', [
            'prompt' => 'A fox',
            'size' => '1024x1024',
            'quality' => 'low',
            'reference_image_count' => 0,
        ])->assertStatus(503);
    }

    public function test_a_pricing_response_we_cannot_read_never_replaces_the_pricing_we_had(): void
    {
        $estimate = fn () => $this->actingAs(User::factory()->create())->postJson('/generations/estimate', [
            'prompt' => 'A fox',
            'size' => '1024x1024',
            'quality' => 'low',
            'reference_image_count' => 0,
        ]);

        $price = $estimate()->assertOk()->json('estimated_price_nanos');

        // The cached pricing expires, and Pixelforge answers 200 with something else entirely.
        $this->travel(10)->minutes();

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(['object' => 'pricing'])]);

        // We keep quoting from the last pricing we could read, however often we ask.
        $estimate()->assertOk()->assertJsonPath('estimated_price_nanos', $price);
        $estimate()->assertOk()->assertJsonPath('estimated_price_nanos', $price);
    }

    public function test_submitting_holds_the_maximum_price_and_queues_the_generation(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $this->giveCredits($user, 1);

        $this->actingAs($user)->post('/generations', [
            'prompt' => str_repeat('a', 400),
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png'],
        ])->assertRedirect('/generations');

        $generation = Generation::query()->sole();

        $this->assertSame('queued', $generation->status);
        $this->assertSame(412_562_500, $generation->estimated_price_nanos);
        $this->assertSame(467_343_750, $generation->max_price_nanos);
        $this->assertSame(2500, $generation->markup_bps);
        $this->assertNull($generation->price_nanos);

        Queue::assertPushed(SubmitGenerationJob::class, fn (SubmitGenerationJob $job) => $job->generationId === $generation->id);

        // Nothing is charged yet, but the most it can cost is no longer spendable.
        $this->actingAs($user)->get('/generations')->assertInertia(fn ($page) => $page
            ->where('credits.balance_nanos', 1_000_000_000)
            ->where('credits.reserved_nanos', 467_343_750)
            ->where('credits.available_nanos', 532_656_250)
            ->has('generations.data', 1)
            ->where('generations.has_in_flight', true));
    }

    public function test_a_new_generation_waits_behind_those_already_in_line(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $this->giveCredits($user, 5);

        // One slot is free, and another user's generation has been waiting for it.
        $this->createGeneration($user, ['provider_id' => 'gen_1', 'status' => 'processing']);
        $this->createGeneration($user, ['provider_id' => 'gen_2', 'status' => 'processing']);

        $earlier = $this->createGeneration(User::factory()->create());
        $earlier->forceFill(['created_at' => now()->subMinute()])->save();

        $this->actingAs($user)->post('/generations', [
            'prompt' => 'A fox',
            'size' => '1024x1024',
            'quality' => 'low',
        ])->assertRedirect('/generations');

        // The slot goes to the one that waited longest, not to the newcomer.
        Queue::assertPushed(SubmitGenerationJob::class, 1);
        Queue::assertPushed(SubmitGenerationJob::class, fn (SubmitGenerationJob $job) => $job->generationId === $earlier->id);
    }

    public function test_a_user_who_cannot_afford_the_maximum_price_is_blocked(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        $this->actingAs($user)->post('/generations', [
            'prompt' => 'A fox in the snow',
            'size' => '1024x1024',
            'quality' => 'low',
        ])->assertSessionHasErrors('credits');

        $this->assertSame(0, Generation::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_credits_held_by_a_running_generation_cannot_be_spent_twice(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        // Enough for one high quality image (at most $0.4673...), not for two.
        $this->giveCredits($user, 0);
        $this->createLedgerEntry($user, 600_000_000);

        $request = ['prompt' => str_repeat('a', 400), 'size' => '1536x1024', 'quality' => 'high', 'reference_images' => []];

        $this->actingAs($user)->post('/generations', $request)->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/generations', $request)->assertSessionHasErrors('credits');

        $this->assertSame(1, Generation::query()->count());
    }

    public function test_invalid_requests_are_rejected_before_anything_is_created(): void
    {
        $user = User::factory()->create();
        $this->giveCredits($user, 5);

        $this->actingAs($user)->post('/generations', [
            'prompt' => '',
            'size' => '4096x4096',
            'quality' => 'ultra',
            'reference_images' => ['not a url', 'ftp://example.com/a.png'],
        ])->assertSessionHasErrors(['prompt', 'size', 'quality', 'reference_images.0', 'reference_images.1']);

        $this->actingAs($user)->post('/generations', [
            'prompt' => str_repeat('a', 4001),
            'size' => '1024x1024',
            'quality' => 'low',
            'reference_images' => array_fill(0, 5, 'https://example.com/a.png'),
        ])->assertSessionHasErrors(['prompt', 'reference_images']);

        $this->assertSame(0, Generation::query()->count());
    }

    public function test_the_whole_flow_from_submitting_to_being_charged(): void
    {
        Http::fake([
            'pixelforge.test/v1/generations' => fn (Request $request) => Http::response([
                'id' => 'gen_abc',
                'object' => 'generation',
                'status' => 'queued',
                'metadata' => $request['metadata'],
                'rates' => $this->pixelforgeRates(),
                'usage' => null,
                'error' => null,
            ], 202),
        ]);

        $user = User::factory()->create();
        $this->giveCredits($user, 1);

        // The queue is synchronous in tests, so the submit job runs right away.
        $this->actingAs($user)->post('/generations', [
            'prompt' => 'A lighthouse on a cliff at dawn',
            'size' => '1536x1024',
            'quality' => 'high',
        ])->assertSessionHasNoErrors();

        $generation = Generation::query()->sole();

        $this->assertSame('gen_abc', $generation->provider_id);
        $this->assertSame('queued', $generation->status);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://pixelforge.test/v1/generations'
            && $request->hasHeader('Authorization', 'Bearer pf_test')
            && $request->hasHeader('Idempotency-Key', $generation->id)
            && $request['metadata'] === ['generation_id' => $generation->id]
            && $request['prompt'] === 'A lighthouse on a cliff at dawn'
            && ! isset($request['reference_images']));

        $this->deliverWebhook($this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded')))
            ->assertNoContent();

        $this->assertSame(1_000_000_000 - self::SUCCEEDED_PRICE_NANOS, $this->balanceNanos($user));

        $this->actingAs($user)->get('/generations')->assertInertia(fn ($page) => $page
            ->where('generations.data.0.status', 'succeeded')
            ->where('generations.data.0.price_nanos', self::SUCCEEDED_PRICE_NANOS)
            ->where('generations.has_in_flight', false)
            ->where('credits.reserved_nanos', 0)
            ->missing('generations.data.0.provider_cost_nanos'));
    }

    public function test_users_only_see_their_own_generations(): void
    {
        $this->createGeneration(User::factory()->create());

        $this->actingAs(User::factory()->create())->get('/generations')
            ->assertInertia(fn ($page) => $page->has('generations.data', 0));
    }

    private function createLedgerEntry(User $user, int $nanos): void
    {
        CreditLedgerEntry::query()->create([
            'user_id' => $user->id,
            'type' => 'purchase',
            'amount_nanos' => $nanos,
        ]);
    }
}
