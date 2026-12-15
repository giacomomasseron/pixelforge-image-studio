<?php

namespace Tests\Feature\Credits;

use App\Models\CreditLedgerEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreditsTest extends TestCase
{
    use RefreshDatabase;

    public function test_buying_a_pack_adds_it_to_the_balance(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/credits', ['dollars' => 10])->assertRedirect();
        $this->actingAs($user)->post('/credits', ['dollars' => 5])->assertRedirect();

        $this->assertSame(15_000_000_000, $this->balanceNanos($user));

        $this->actingAs($user)->get('/credits')->assertInertia(fn ($page) => $page
            ->component('credits/Index')
            ->where('credits.balance_nanos', 15_000_000_000)
            ->where('credits.available_nanos', 15_000_000_000)
            ->has('entries', 2)
            ->where('entries.0.type', 'purchase')
            ->where('entries.0.amount_nanos', 5_000_000_000));
    }

    public function test_only_the_offered_packs_can_be_bought(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/credits', ['dollars' => 1_000_000])->assertSessionHasErrors('dollars');
        $this->actingAs($user)->post('/credits', ['dollars' => -5])->assertSessionHasErrors('dollars');

        $this->assertSame(0, $this->balanceNanos($user));
    }

    public function test_a_new_account_starts_with_the_welcome_credits(): void
    {
        config(['credits.welcome_bonus_dollars' => 2]);

        $this->post(route('register.store'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $entry = CreditLedgerEntry::query()->sole();

        $this->assertSame('welcome_bonus', $entry->type);
        $this->assertSame(2_000_000_000, $entry->amount_nanos);
    }

    public function test_a_charge_is_listed_with_the_prompt_it_paid_for(): void
    {
        $user = User::factory()->create();
        $generation = $this->createGeneration($user, ['provider_id' => 'gen_1', 'prompt' => 'A red fox']);

        $this->deliverWebhook($this->webhookEvent('evt_1', $this->providerGeneration($generation, 'succeeded')));

        $this->actingAs($user)->get('/credits')->assertInertia(fn ($page) => $page
            ->where('entries.0.type', 'generation_charge')
            ->where('entries.0.amount_nanos', -self::SUCCEEDED_PRICE_NANOS)
            ->where('entries.0.prompt', 'A red fox'));
    }
}
