<?php

declare(strict_types=1);

namespace App\Entities;

use GiacomoMasseroni\PHPCleanArchitecture\Contracts\EntityInterface;

/**
 * How many tokens of each kind a generation used (or is expected to use).
 */
final readonly class TokenUsage implements EntityInterface
{
    public function __construct(
        public int $inputText,
        public int $inputImage,
        public int $output,
        public int $reasoning,
    ) {}

    /**
     * @param  array<array-key, mixed>  $usage  The "usage" object of a Pixelforge generation.
     */
    public static function fromArray(array $usage): self
    {
        return new self(
            self::count($usage, 'input_text_tokens'),
            self::count($usage, 'input_image_tokens'),
            self::count($usage, 'output_tokens'),
            self::count($usage, 'reasoning_tokens'),
        );
    }

    /**
     * @param  array<array-key, mixed>  $usage
     */
    private static function count(array $usage, string $key): int
    {
        $value = $usage[$key] ?? null;

        if (! is_int($value) || $value < 0) {
            throw new \InvalidArgumentException("Token usage is missing a valid [{$key}].");
        }

        return $value;
    }
}
