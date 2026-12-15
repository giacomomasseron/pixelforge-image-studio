<?php

declare(strict_types=1);

namespace App\Entities;

use GiacomoMasseroni\PHPCleanArchitecture\Contracts\EntityInterface;
use InvalidArgumentException;

/**
 * Pixelforge's published pricing (GET /v1/pricing): the rates, and how tokens are counted.
 *
 * Nothing here is hardcoded, because Pixelforge can change its prices.
 */
final readonly class PricingTable implements EntityInterface
{
    private const BASIS_POINTS = 10_000;

    /**
     * @param  array<string, array<string, int>>  $outputTokens  Exact output tokens, by quality then size.
     * @param  array<string, array{min: int, max: int}>  $reasoningTokens  The reasoning range, by quality.
     */
    public function __construct(
        public TokenRates $rates,
        public int $charactersPerTextToken,
        public int $textTokenVarianceBps,
        public int $tokensPerReferenceImage,
        public array $outputTokens,
        public array $reasoningTokens,
    ) {}

    /**
     * @param  array<array-key, mixed>  $pricing  The decoded /v1/pricing response.
     */
    public static function fromArray(array $pricing): self
    {
        $tokens = $pricing['tokens'] ?? null;
        $rates = $pricing['rates'] ?? null;

        if (! is_array($tokens) || ! is_array($rates)) {
            throw new InvalidArgumentException('The pricing response has no rates or token rules.');
        }

        $charactersPerTextToken = $tokens['characters_per_text_token'] ?? null;
        $variance = $tokens['text_token_variance'] ?? null;
        $perReferenceImage = $tokens['per_reference_image'] ?? null;

        if (! is_int($charactersPerTextToken) || $charactersPerTextToken < 1
            || ! is_int($perReferenceImage)
            || ! (is_int($variance) || is_float($variance))) {
            throw new InvalidArgumentException('The pricing response has invalid token rules.');
        }

        $outputTokens = [];

        foreach (is_array($tokens['output'] ?? null) ? $tokens['output'] : [] as $quality => $sizes) {
            foreach (is_array($sizes) ? $sizes : [] as $size => $count) {
                if (is_int($count)) {
                    $outputTokens[(string) $quality][(string) $size] = $count;
                }
            }
        }

        $reasoningTokens = [];

        foreach (is_array($tokens['reasoning'] ?? null) ? $tokens['reasoning'] : [] as $quality => $range) {
            if (is_array($range) && is_int($range['min'] ?? null) && is_int($range['max'] ?? null)) {
                $reasoningTokens[(string) $quality] = ['min' => $range['min'], 'max' => $range['max']];
            }
        }

        return new self(
            TokenRates::fromArray($rates),
            $charactersPerTextToken,
            (int) round($variance * self::BASIS_POINTS),
            $perReferenceImage,
            $outputTokens,
            $reasoningTokens,
        );
    }

    /**
     * Quote a generation before it runs.
     *
     * - Reference images and output tokens are exact.
     * - Text tokens are ceil(characters / 4), give or take 15%.
     * - Reasoning tokens fall anywhere in a range set by the quality; we expect the middle.
     */
    public function estimate(int $promptCharacters, string $size, string $quality, int $referenceImages, int $markupBps): CostEstimate
    {
        $output = $this->outputTokens[$quality][$size] ?? null;
        $reasoning = $this->reasoningTokens[$quality] ?? null;

        if ($output === null || $reasoning === null) {
            throw new InvalidArgumentException("Pixelforge has no pricing for a [{$quality}] [{$size}] image.");
        }

        $text = intdiv($promptCharacters + $this->charactersPerTextToken - 1, $this->charactersPerTextToken);
        $image = $referenceImages * $this->tokensPerReferenceImage;

        $lowest = new TokenUsage(
            intdiv($text * (self::BASIS_POINTS - $this->textTokenVarianceBps), self::BASIS_POINTS),
            $image,
            $output,
            $reasoning['min'],
        );

        $expected = new TokenUsage(
            $text,
            $image,
            $output,
            intdiv($reasoning['min'] + $reasoning['max'] + 1, 2),
        );

        $highest = new TokenUsage(
            intdiv($text * (self::BASIS_POINTS + $this->textTokenVarianceBps) + self::BASIS_POINTS - 1, self::BASIS_POINTS),
            $image,
            $output,
            $reasoning['max'],
        );

        return new CostEstimate(
            $lowest,
            $expected,
            $highest,
            $this->rates->costOf($lowest)->withMarkup($markupBps),
            $this->rates->costOf($expected)->withMarkup($markupBps),
            $this->rates->costOf($highest)->withMarkup($markupBps),
            $this->rates,
            $markupBps,
        );
    }
}
