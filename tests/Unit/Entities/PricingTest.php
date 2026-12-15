<?php

namespace Tests\Unit\Entities;

use App\Entities\PricingTable;
use App\Entities\TokenRates;
use App\Entities\TokenUsage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Every expected number in here comes from Pixelforge's documentation.
 */
class PricingTest extends TestCase
{
    public function test_cost_is_tokens_times_rate_for_each_kind_of_token(): void
    {
        // The documentation's "most a generation can cost" example: $0.373875.
        $cost = $this->rates()->costOf(new TokenUsage(115, 1530, 6450, 8000));

        $this->assertSame('0.373875000', $cost->toDecimal());
    }

    public function test_cost_matches_the_usage_example_from_the_documentation(): void
    {
        // GET /v1/usage example: 41 text, 3,300 output and 2,950 reasoning tokens bill $0.169080.
        $cost = $this->rates()->costOf(new TokenUsage(41, 0, 3300, 2950));

        $this->assertSame('0.169080000', $cost->toDecimal());
    }

    public function test_a_single_token_costs_a_millionth_of_its_rate(): void
    {
        $rates = TokenRates::fromArray([
            'input_text_tokens' => '1.00',
            'input_image_tokens' => '1.00',
            'output_tokens' => '1.00',
            'reasoning_tokens' => '1.00',
        ]);

        $this->assertSame('0.000001000', $rates->costOf(new TokenUsage(1, 0, 0, 0))->toDecimal());
    }

    public function test_an_estimate_spans_the_least_and_the_most_a_generation_can_cost(): void
    {
        // A 400 character prompt, 2 reference images, high quality, 1536x1024.
        $estimate = $this->table()->estimate(400, '1536x1024', 'high', 2, markupBps: 2500);

        // Text: 400 / 4 = 100 tokens, give or take 15%.
        $this->assertSame([85, 100, 115], [
            $estimate->lowestUsage->inputText,
            $estimate->expectedUsage->inputText,
            $estimate->highestUsage->inputText,
        ]);

        // Reasoning: anywhere from 1,000 to 8,000 for high quality; we expect the middle.
        $this->assertSame([1000, 4500, 8000], [
            $estimate->lowestUsage->reasoning,
            $estimate->expectedUsage->reasoning,
            $estimate->highestUsage->reasoning,
        ]);

        // Reference images and output tokens are exact.
        $this->assertSame(1530, $estimate->expectedUsage->inputImage);
        $this->assertSame(6450, $estimate->expectedUsage->output);

        // The most it can cost is the documentation's $0.373875, plus 25%.
        $this->assertSame(467_343_750, $estimate->highestPrice->nanos);
        $this->assertSame(357_781_250, $estimate->lowestPrice->nanos);
        $this->assertSame(412_562_500, $estimate->expectedPrice->nanos);
    }

    public function test_text_tokens_round_up_to_a_whole_token(): void
    {
        $estimate = $this->table()->estimate(5, '1024x1024', 'low', 0, markupBps: 0);

        // 5 characters is 2 tokens; 15% more is 2.3, so at most 3.
        $this->assertSame(2, $estimate->expectedUsage->inputText);
        $this->assertSame(1, $estimate->lowestUsage->inputText);
        $this->assertSame(3, $estimate->highestUsage->inputText);
    }

    public function test_it_refuses_a_size_or_quality_pixelforge_has_no_price_for(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->table()->estimate(10, '2048x2048', 'high', 0, markupBps: 2500);
    }

    private function rates(): TokenRates
    {
        return TokenRates::fromArray([
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ]);
    }

    private function table(): PricingTable
    {
        return PricingTable::fromArray([
            'rates' => $this->rates()->toArray(),
            'tokens' => [
                'characters_per_text_token' => 4,
                'text_token_variance' => 0.15,
                'per_reference_image' => 765,
                'output' => [
                    'low' => ['1024x1024' => 280],
                    'high' => ['1536x1024' => 6450],
                ],
                'reasoning' => [
                    'low' => ['min' => 0, 'max' => 500],
                    'high' => ['min' => 1000, 'max' => 8000],
                ],
            ],
        ]);
    }
}
