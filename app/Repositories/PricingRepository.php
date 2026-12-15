<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Entities\PricingTable;
use App\Exceptions\PixelforgeException;
use App\Exceptions\PricingUnavailableException;
use App\Services\PixelforgeService;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\RepositoryInterface;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Pixelforge's current pricing, and the quotes we derive from it.
 */
final class PricingRepository implements RepositoryInterface
{
    private const CACHE_KEY = 'pixelforge.pricing';

    private const LAST_KNOWN_CACHE_KEY = 'pixelforge.pricing.last_known';

    public function __construct(private readonly PixelforgeService $pixelforge) {}

    /**
     * What a generation is expected to cost the user, and the least and most it could cost.
     *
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
     *
     * @throws PricingUnavailableException
     */
    public function estimate(string $prompt, string $size, string $quality, int $referenceImages): array
    {
        return $this->table()
            // Pixelforge counts Unicode characters, not bytes.
            ->estimate(mb_strlen($prompt), $size, $quality, $referenceImages, (int) config('credits.markup_bps'))
            ->toArray();
    }

    /**
     * Pricing is read from Pixelforge rather than hardcoded, and cached for a few minutes.
     * If Pixelforge can't be reached we keep quoting from the last pricing we saw: the
     * actual charge never depends on it, only on the rates fixed on each generation.
     *
     * @throws PricingUnavailableException
     */
    private function table(): PricingTable
    {
        $cached = Cache::get(self::CACHE_KEY);

        // Only pricing that was read successfully is ever cached.
        if (is_array($cached)) {
            return PricingTable::fromArray($cached);
        }

        try {
            $pricing = $this->pixelforge->pricing();
            $table = PricingTable::fromArray($pricing);

            Cache::put(self::CACHE_KEY, $pricing, (int) config('pixelforge.pricing_cache_seconds'));
            Cache::forever(self::LAST_KNOWN_CACHE_KEY, $pricing);

            return $table;
        } catch (PixelforgeException|InvalidArgumentException $exception) {
            // Unreachable, or an answer we can't read: neither replaces what we already have.
            report($exception);
        }

        $lastKnown = Cache::get(self::LAST_KNOWN_CACHE_KEY);

        try {
            return PricingTable::fromArray(is_array($lastKnown) ? $lastKnown : []);
        } catch (InvalidArgumentException) {
            throw new PricingUnavailableException;
        }
    }
}
