<?php

declare(strict_types=1);

namespace App\Entities;

use GiacomoMasseroni\PHPCleanArchitecture\Contracts\EntityInterface;

/**
 * What a generation is going to cost the user, quoted before it runs.
 *
 * Text and reasoning tokens are only known once Pixelforge finishes, so the quote is a
 * range: the expected price is what we show, the highest is what we hold from the balance.
 */
final readonly class CostEstimate implements EntityInterface
{
    public function __construct(
        public TokenUsage $lowestUsage,
        public TokenUsage $expectedUsage,
        public TokenUsage $highestUsage,
        public Money $lowestPrice,
        public Money $expectedPrice,
        public Money $highestPrice,
        public TokenRates $rates,
        public int $markupBps,
    ) {}

    /**
     * @return array{
     *     estimated_price_nanos: int,
     *     min_price_nanos: int,
     *     max_price_nanos: int,
     *     markup_bps: int,
     *     rates: array{input_text_tokens: string, input_image_tokens: string, output_tokens: string, reasoning_tokens: string},
     *     tokens: array{
     *         input_text: array{min: int, expected: int, max: int},
     *         input_image: int,
     *         output: int,
     *         reasoning: array{min: int, expected: int, max: int},
     *     },
     * }
     */
    public function toArray(): array
    {
        return [
            'estimated_price_nanos' => $this->expectedPrice->nanos,
            'min_price_nanos' => $this->lowestPrice->nanos,
            'max_price_nanos' => $this->highestPrice->nanos,
            'markup_bps' => $this->markupBps,
            'rates' => $this->rates->toArray(),
            'tokens' => [
                'input_text' => [
                    'min' => $this->lowestUsage->inputText,
                    'expected' => $this->expectedUsage->inputText,
                    'max' => $this->highestUsage->inputText,
                ],
                'input_image' => $this->expectedUsage->inputImage,
                'output' => $this->expectedUsage->output,
                'reasoning' => [
                    'min' => $this->lowestUsage->reasoning,
                    'expected' => $this->expectedUsage->reasoning,
                    'max' => $this->highestUsage->reasoning,
                ],
            ],
        ];
    }
}
