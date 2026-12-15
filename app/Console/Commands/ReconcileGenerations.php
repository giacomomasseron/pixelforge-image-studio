<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\UseCases\ReconcileGenerationsUseCase;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('generations:reconcile')]
#[Description('Poll Pixelforge for generations whose webhooks never arrived')]
final class ReconcileGenerations extends Command
{
    public function handle(ReconcileGenerationsUseCase $reconcileGenerations): int
    {
        $polled = $reconcileGenerations->run();

        $this->info("Polled {$polled} generation(s).");

        return self::SUCCESS;
    }
}
