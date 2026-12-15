<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Repositories\TransactionRepository;
use App\Repositories\WebhookEventRepository;
use App\Services\PixelforgeService;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use InvalidArgumentException;

/**
 * Receive one webhook delivery from Pixelforge.
 *
 * Deliveries are "at least once, in any order", so this must be safe to run twice for
 * the same event and with events arriving in the wrong order.
 */
final class HandlePixelforgeWebhookUseCase extends BaseUseCase implements UseCaseInterface
{
    public const PROCESSED = 'processed';

    public const DUPLICATE = 'duplicate';

    public const INVALID_SIGNATURE = 'invalid_signature';

    public const MALFORMED = 'malformed';

    public function __construct(
        private readonly PixelforgeService $pixelforge,
        private readonly TransactionRepository $transactions,
        private readonly WebhookEventRepository $events,
        private readonly SyncGenerationUseCase $syncGeneration,
    ) {}

    /**
     * @return string One of the constants above.
     */
    public function handle(mixed ...$arguments): mixed
    {
        $payload = $arguments[0] ?? null;
        $signature = $arguments[1] ?? null;

        if (! is_string($payload) || ! is_string($signature)) {
            throw new InvalidArgumentException('HandlePixelforgeWebhookUseCase expects the raw body and the signature header.');
        }

        return $this->receive($payload, $signature);
    }

    private function receive(string $payload, string $signature): string
    {
        // Anyone can POST to the endpoint: verify against the raw body before decoding it.
        if (! $this->pixelforge->isValidWebhookSignature($payload, $signature)) {
            return self::INVALID_SIGNATURE;
        }

        $event = json_decode($payload, true);

        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null)) {
            return self::MALFORMED;
        }

        $generation = is_array($event['data'] ?? null) ? ($event['data']['object'] ?? null) : null;
        $generationId = is_array($generation) && is_string($generation['id'] ?? null) ? $generation['id'] : null;

        // Recording the event and acting on it share a transaction. If acting on it fails,
        // the event is not recorded either, we answer with an error, and Pixelforge retries.
        return $this->transactions->run(function () use ($event, $generation, $generationId): string {
            if (! $this->events->recordOnce($event['id'], $event['type'], $generationId, $event)) {
                return self::DUPLICATE;
            }

            // We go by the status inside the generation object, not by the event's name,
            // and SyncGenerationUseCase never moves a generation backwards.
            if (is_array($generation) && str_starts_with($event['type'], 'generation.')) {
                $this->syncGeneration->run($generation);
            }

            return self::PROCESSED;
        });
    }
}
