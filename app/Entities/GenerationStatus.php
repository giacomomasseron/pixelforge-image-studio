<?php

declare(strict_types=1);

namespace App\Entities;

use GiacomoMasseroni\PHPCleanArchitecture\Contracts\EntityInterface;

/**
 * Where a generation is in its life: queued -> processing -> succeeded or failed.
 */
enum GenerationStatus: string implements EntityInterface
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /**
     * The statuses of a generation that is still running, as stored in the database.
     *
     * @return list<string>
     */
    public static function inFlightValues(): array
    {
        return [self::Queued->value, self::Processing->value];
    }

    public function isFinal(): bool
    {
        return $this === self::Succeeded || $this === self::Failed;
    }

    /**
     * A generation only ever moves forward, and never leaves a final status.
     *
     * This is what makes late and repeated webhooks harmless: a "processing" event that
     * arrives after "succeeded", or a second "succeeded", is simply not a step forward.
     */
    public function canAdvanceTo(self $next): bool
    {
        return ! $this->isFinal() && $next->step() > $this->step();
    }

    private function step(): int
    {
        return match ($this) {
            self::Queued => 0,
            self::Processing => 1,
            self::Succeeded, self::Failed => 2,
        };
    }
}
