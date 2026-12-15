<?php

declare(strict_types=1);

namespace App\Listeners;

use App\UseCases\GrantWelcomeCreditsUseCase;
use Illuminate\Auth\Events\Registered;

final class GrantWelcomeCredits
{
    public function __construct(private readonly GrantWelcomeCreditsUseCase $grantWelcomeCredits) {}

    public function handle(Registered $event): void
    {
        $this->grantWelcomeCredits->run((int) $event->user->getAuthIdentifier());
    }
}
