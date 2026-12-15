<?php

declare(strict_types=1);

namespace App\Entities;

use DateTimeImmutable;
use DateTimeZone;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\EntityInterface;
use InvalidArgumentException;
use LogicException;

/**
 * A generation as Pixelforge describes it at one moment in time: the object returned by
 * its API and carried in every webhook.
 */
final readonly class ProviderGeneration implements EntityInterface
{
    /**
     * The metadata key in which we send our own generation id to Pixelforge.
     */
    public const LOCAL_ID_METADATA_KEY = 'generation_id';

    public function __construct(
        public string $id,
        public GenerationStatus $status,
        public ?string $localId,
        public ?TokenUsage $usage,
        public ?TokenRates $rates,
        public ?string $imageUrl,
        public ?DateTimeImmutable $imageUrlExpiresAt,
        public ?string $errorCode,
        public ?string $errorMessage,
        public ?DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $completedAt,
    ) {}

    /**
     * @param  array<array-key, mixed>  $generation
     */
    public static function fromArray(array $generation): self
    {
        $id = $generation['id'] ?? null;
        $status = GenerationStatus::tryFrom(self::string($generation['status'] ?? null) ?? '');

        if (! is_string($id) || $id === '' || $status === null) {
            throw new InvalidArgumentException('Not a Pixelforge generation object.');
        }

        $metadata = is_array($generation['metadata'] ?? null) ? $generation['metadata'] : [];
        $error = is_array($generation['error'] ?? null) ? $generation['error'] : [];

        return new self(
            $id,
            $status,
            self::string($metadata[self::LOCAL_ID_METADATA_KEY] ?? null),
            is_array($generation['usage'] ?? null) ? TokenUsage::fromArray($generation['usage']) : null,
            is_array($generation['rates'] ?? null) ? TokenRates::fromArray($generation['rates']) : null,
            self::string($generation['image_url'] ?? null),
            self::time($generation['image_url_expires_at'] ?? null),
            self::string($error['code'] ?? null),
            self::string($error['message'] ?? null),
            self::time($generation['started_at'] ?? null),
            self::time($generation['completed_at'] ?? null),
        );
    }

    /**
     * What Pixelforge billed us for this generation.
     *
     * The API never returns a price, so it is worked out from the token usage and from the
     * rates fixed on the generation when it was created. Only succeeded generations are billed.
     */
    public function cost(): Money
    {
        if ($this->status !== GenerationStatus::Succeeded) {
            return Money::zero();
        }

        if ($this->usage === null || $this->rates === null) {
            throw new LogicException("Succeeded generation [{$this->id}] came without usage or rates.");
        }

        return $this->rates->costOf($this->usage);
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function time(mixed $value): ?DateTimeImmutable
    {
        return is_string($value) && $value !== ''
            ? (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))
            : null;
    }
}
