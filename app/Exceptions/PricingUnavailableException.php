<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Pixelforge's pricing could not be fetched and we have no earlier copy to fall back on,
 * so we cannot quote (or safely start) a generation right now.
 */
final class PricingUnavailableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Pricing is unavailable right now. Please try again in a moment.');
    }
}
