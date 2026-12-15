<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['credits.admin_emails' => ['admin@example.com']]);
    }

    public function test_only_operators_can_open_the_report(): void
    {
        $this->get('/admin/report')->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get('/admin/report')->assertForbidden();
    }

    public function test_an_operators_email_only_counts_once_it_is_verified(): void
    {
        config(['credits.admin_emails' => ['admin@example.com', 'ops@example.com']]);

        // Anyone can register with an operator's address before the operator does...
        $this->actingAs(User::factory()->unverified()->create(['email' => 'admin@example.com']))
            ->get('/admin/report')
            ->assertForbidden();

        // ...or switch an existing account to one, which makes it unverified again.
        $user = User::factory()->create();

        $this->actingAs($user)->patch('/settings/profile', ['name' => $user->name, 'email' => 'ops@example.com']);

        $this->assertSame('ops@example.com', $user->refresh()->email);
        $this->actingAs($user)->get('/admin/report')->assertForbidden();
    }

    public function test_a_deleted_account_keeps_its_generations_and_charges_in_the_report(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $alice = User::factory()->create(['name' => 'Alice']);

        $this->giveCredits($alice, 1);
        $this->succeed($alice, 'gen_1', '2026-11-04T10:00:00Z');

        $alice->delete();

        $this->assertDatabaseCount('generations', 1);
        $this->assertDatabaseCount('credit_ledger_entries', 2);

        Http::fake(['pixelforge.test/v1/usage*' => Http::response([
            'object' => 'usage',
            'data' => [['date' => '2026-11-04', 'generations' => 1, 'cost_usd' => '0.305510000']],
        ])]);

        $this->actingAs($admin)
            ->get('/admin/report?start_date=2026-11-04&end_date=2026-11-04')
            ->assertInertia(fn ($page) => $page
                ->where('report.days.0.matches_pixelforge', true)
                ->where('report.days.0.users.0.name', 'Deleted user')
                ->has('report.users', 1)
                ->where('report.users.0.user_id', null)
                ->where('report.users.0.name', 'Deleted user')
                ->where('report.users.0.spend_nanos', self::SUCCEEDED_PRICE_NANOS)
                ->where('report.users.0.provider_cost_nanos', self::SUCCEEDED_COST_NANOS));
    }

    public function test_it_reports_spend_cost_and_profit_per_day_and_per_user_and_checks_them_against_pixelforge(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);

        // Day one: Alice twice, Bob once. Day two: Alice once, plus a failed one that is free.
        $this->succeed($alice, 'gen_1', '2026-11-04T10:00:00Z');
        $this->succeed($alice, 'gen_2', '2026-11-04T23:59:59Z');
        $this->succeed($bob, 'gen_3', '2026-11-04T12:00:00Z');
        $this->succeed($alice, 'gen_4', '2026-11-05T00:00:00Z');

        $failed = $this->createGeneration($bob, ['provider_id' => 'gen_5']);
        $this->deliverWebhook($this->webhookEvent('evt_gen_5', $this->providerGeneration($failed, 'failed', ['completed_at' => '2026-11-05T09:00:00Z'])));

        // Pixelforge agrees about day one, and bills one more generation than we know of on day two.
        Http::fake(['pixelforge.test/v1/usage*' => Http::response([
            'object' => 'usage',
            'data' => [
                ['date' => '2026-11-04', 'generations' => 3, 'cost_usd' => '0.916530000'],
                ['date' => '2026-11-05', 'generations' => 2, 'cost_usd' => '0.611020000'],
                ['date' => '2026-11-06', 'generations' => 0, 'cost_usd' => '0.000000000'],
            ],
        ])]);

        $cost = self::SUCCEEDED_COST_NANOS;
        $price = self::SUCCEEDED_PRICE_NANOS;

        $this->actingAs($admin)
            ->get('/admin/report?start_date=2026-11-04&end_date=2026-11-06')
            ->assertInertia(fn ($page) => $page
                ->component('admin/Report')
                ->where('report.pixelforge_available', true)
                ->has('report.days', 2)
                // Newest day first.
                ->where('report.days.0.date', '2026-11-05')
                ->where('report.days.0.generations', 1)
                ->where('report.days.0.spend_nanos', $price)
                ->where('report.days.0.provider_cost_nanos', $cost)
                ->where('report.days.0.pixelforge_cost_nanos', 611_020_000)
                ->where('report.days.0.matches_pixelforge', false)
                ->where('report.days.1.date', '2026-11-04')
                ->where('report.days.1.generations', 3)
                ->where('report.days.1.spend_nanos', 3 * $price)
                ->where('report.days.1.provider_cost_nanos', 3 * $cost)
                ->where('report.days.1.profit_nanos', 3 * ($price - $cost))
                ->where('report.days.1.pixelforge_cost_nanos', 916_530_000)
                ->where('report.days.1.matches_pixelforge', true)
                ->has('report.days.1.users', 2)
                ->has('report.users', 2)
                ->where('report.users.0.name', 'Alice')
                ->where('report.users.0.generations', 3)
                ->where('report.users.0.spend_nanos', 3 * $price)
                ->where('report.users.1.name', 'Bob')
                ->where('report.users.1.profit_nanos', $price - $cost)
                ->where('report.total.generations', 4)
                ->where('report.total.spend_nanos', 4 * $price)
                ->where('report.total.provider_cost_nanos', 4 * $cost)
                ->where('report.total.profit_nanos', 4 * ($price - $cost))
                ->where('report.total.matches_pixelforge', false));

        Http::assertSent(fn ($request) => $request['start_date'] === '2026-11-04' && $request['end_date'] === '2026-11-06');
    }

    public function test_the_report_is_still_shown_when_pixelforge_cannot_be_reached(): void
    {
        Http::fake(['pixelforge.test/v1/usage*' => Http::response(['error' => ['code' => 'overloaded']], 503)]);

        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->succeed($admin, 'gen_1', now()->utc()->format('Y-m-d\TH:i:s\Z'));

        $this->actingAs($admin)->get('/admin/report')->assertInertia(fn ($page) => $page
            ->where('report.pixelforge_available', false)
            ->where('report.days.0.pixelforge_cost_nanos', null)
            ->where('report.days.0.matches_pixelforge', null)
            ->where('report.total.spend_nanos', self::SUCCEEDED_PRICE_NANOS));
    }

    public function test_the_range_cannot_be_longer_than_pixelforge_allows(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);

        $this->actingAs($admin)
            ->get('/admin/report?start_date=2026-01-01&end_date=2026-06-01')
            ->assertSessionHasErrors('end_date');
    }

    private function succeed(User $user, string $providerId, string $completedAt): void
    {
        $generation = $this->createGeneration($user, ['provider_id' => $providerId]);

        $this->deliverWebhook($this->webhookEvent(
            'evt_'.$providerId,
            $this->providerGeneration($generation, 'succeeded', ['completed_at' => $completedAt]),
        ))->assertNoContent();
    }
}
