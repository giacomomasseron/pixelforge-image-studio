<?php

declare(strict_types=1);

namespace App\Entities;

use GiacomoMasseroni\PHPCleanArchitecture\Contracts\EntityInterface;
use InvalidArgumentException;

/**
 * An exact amount of US dollars, held as an integer number of nanodollars.
 *
 * Pixelforge bills to nine decimal places ("0.046125000"), so a nanodollar is the
 * smallest amount that can ever appear. Integers never drift the way floats do.
 */
final readonly class Money implements EntityInterface
{
    public const NANOS_PER_DOLLAR = 1_000_000_000;

    private const DECIMALS = 9;

    private const BASIS_POINTS = 10_000;

    private function __construct(public int $nanos) {}

    public static function fromNanos(int $nanos): self
    {
        return new self($nanos);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public static function fromDollars(int $dollars): self
    {
        return new self($dollars * self::NANOS_PER_DOLLAR);
    }

    /**
     * Parse a decimal string such as "12.50" or "0.046125000" without going through a float.
     */
    public static function fromDecimal(string $decimal): self
    {
        if (preg_match('/^(\d+)(?:\.(\d+))?$/', $decimal, $parts) !== 1) {
            throw new InvalidArgumentException("[{$decimal}] is not a decimal amount.");
        }

        $fraction = $parts[2] ?? '';

        if (strlen(rtrim($fraction, '0')) > self::DECIMALS) {
            throw new InvalidArgumentException("[{$decimal}] is more precise than a nanodollar.");
        }

        $fraction = str_pad(substr($fraction, 0, self::DECIMALS), self::DECIMALS, '0');

        return new self(((int) $parts[1]) * self::NANOS_PER_DOLLAR + (int) $fraction);
    }

    public function plus(self $other): self
    {
        return new self($this->nanos + $other->nanos);
    }

    /**
     * Add a markup given in basis points (2500 = 25%).
     *
     * A fraction of a nanodollar is rounded up, so we never charge less than cost plus
     * markup. With Pixelforge's current rates the result is always exact.
     */
    public function withMarkup(int $basisPoints): self
    {
        $scaled = $this->nanos * (self::BASIS_POINTS + $basisPoints);

        return new self(intdiv($scaled + self::BASIS_POINTS - 1, self::BASIS_POINTS));
    }

    /**
     * The amount with all nine decimal places, in the format Pixelforge uses.
     */
    public function toDecimal(): string
    {
        return sprintf(
            '%d.%09d',
            intdiv($this->nanos, self::NANOS_PER_DOLLAR),
            $this->nanos % self::NANOS_PER_DOLLAR,
        );
    }
}
