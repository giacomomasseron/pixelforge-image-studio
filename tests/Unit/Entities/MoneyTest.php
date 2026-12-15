<?php

namespace Tests\Unit\Entities;

use App\Entities\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_it_parses_decimal_strings_exactly(): void
    {
        $this->assertSame(46_125_000, Money::fromDecimal('0.046125000')->nanos);
        $this->assertSame(12_500_000_000, Money::fromDecimal('12.50')->nanos);
        $this->assertSame(5_000_000_000, Money::fromDecimal('5')->nanos);
        $this->assertSame(1, Money::fromDecimal('0.000000001')->nanos);
    }

    public function test_it_prints_all_nine_decimal_places_like_pixelforge(): void
    {
        $this->assertSame('0.046125000', Money::fromNanos(46_125_000)->toDecimal());
        $this->assertSame('3.000000000', Money::fromDollars(3)->toDecimal());
    }

    #[DataProvider('invalidDecimals')]
    public function test_it_refuses_anything_that_is_not_an_exact_amount(string $decimal): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::fromDecimal($decimal);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidDecimals(): array
    {
        return [
            'negative' => ['-1.00'],
            'scientific notation' => ['1e-9'],
            'not a number' => ['abc'],
            'finer than a nanodollar' => ['0.0000000001'],
        ];
    }

    public function test_a_25_percent_markup_is_exact_when_it_can_be(): void
    {
        // $0.373875 x 1.25 = $0.46734375
        $this->assertSame(467_343_750, Money::fromNanos(373_875_000)->withMarkup(2500)->nanos);
    }

    public function test_a_markup_that_leaves_a_fraction_of_a_nanodollar_rounds_up(): void
    {
        // 1 nanodollar x 1.25 = 1.25, charged as 2: never less than cost plus markup.
        $this->assertSame(2, Money::fromNanos(1)->withMarkup(2500)->nanos);
        $this->assertSame(0, Money::zero()->withMarkup(2500)->nanos);
    }
}
