<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The user's available credits don't cover the most this generation could cost.
 */
final class InsufficientCreditsException extends RuntimeException
{
    public function __construct(
        public readonly int $requiredNanos,
        public readonly int $availableNanos,
    ) {
        parent::__construct('You don\'t have enough credits for this generation. Buy credits to continue.');
    }
}
