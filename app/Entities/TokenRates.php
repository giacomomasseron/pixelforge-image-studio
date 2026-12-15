<?php

declare(strict_types=1);

namespace App\Entities;

use GiacomoMasseroni\PHPCleanArchitecture\Contracts\EntityInterface;
use InvalidArgumentException;

/**
 * Pixelforge's price for each kind of token, in US dollars per one million tokens.
 */
final readonly class TokenRates implements EntityInterface
{
    private const TOKENS_PER_RATE = 1_000_000;

    public function __construct(
        public Money $inputText,
        public Money $inputImage,
        public Money $output,
        public Money $reasoning,
    ) {}

    /**
     * @param  array<array-key, mixed>  $rates  The "rates" object from /v1/pricing or from a generation.
     */
    public static function fromArray(array $rates): self
    {
        return new self(
            self::rate($rates, 'input_text_tokens'),
            self::rate($rates, 'input_image_tokens'),
            self::rate($rates, 'output_tokens'),
            self::rate($rates, 'reasoning_tokens'),
        );
    }

    /**
     * What Pixelforge bills for this usage: tokens x rate, summed over the four kinds.
     *
     * The sum is taken before dividing by a million, so nothing is rounded along the way.
     * Pixelforge's amounts are exact to the nanodollar; should a future rate ever leave a
     * remainder, we round our cost up rather than under-record it.
     */
    public function costOf(TokenUsage $usage): Money
    {
        $nanosPerMillionTokens = $usage->inputText * $this->inputText->nanos
            + $usage->inputImage * $this->inputImage->nanos
            + $usage->output * $this->output->nanos
            + $usage->reasoning * $this->reasoning->nanos;

        return Money::fromNanos(intdiv($nanosPerMillionTokens + self::TOKENS_PER_RATE - 1, self::TOKENS_PER_RATE));
    }

    /**
     * @return array{input_text_tokens: string, input_image_tokens: string, output_tokens: string, reasoning_tokens: string}
     */
    public function toArray(): array
    {
        return [
            'input_text_tokens' => $this->inputText->toDecimal(),
            'input_image_tokens' => $this->inputImage->toDecimal(),
            'output_tokens' => $this->output->toDecimal(),
            'reasoning_tokens' => $this->reasoning->toDecimal(),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $rates
     */
    private static function rate(array $rates, string $key): Money
    {
        $value = $rates[$key] ?? null;

        if (! is_string($value)) {
            throw new InvalidArgumentException("Rates are missing a decimal string for [{$key}].");
        }

        return Money::fromDecimal($value);
    }
}
