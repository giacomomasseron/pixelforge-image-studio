<?php

namespace Database\Seeders;

use App\Models\User;
use App\UseCases\PurchaseCreditsUseCase;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // A demo account (password: "password") with a few credits to spend.
        $user = User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

        app(PurchaseCreditsUseCase::class)->run($user->id, 5);
    }
}
