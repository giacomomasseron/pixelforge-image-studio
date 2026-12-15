<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PixelforgeException;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\ServiceInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A thin wrapper around the Pixelforge HTTP API.
 *
 * It speaks plain arrays and knows nothing about our own generations, prices or users.
 * It never retries by itself: callers decide when it is worth trying again.
 */
final class PixelforgeService implements ServiceInterface
{
    /**
     * GET /v1/pricing: the current rates and token rules. Needs no API key.
     *
     * @return array<array-key, mixed>
     *
     * @throws PixelforgeException
     */
    public function pricing(): array
    {
        return $this->send(fn (): Response => $this->request(authenticated: false)->get('/pricing'));
    }

    /**
     * POST /v1/generations.
     *
     * The idempotency key makes a retry safe: Pixelforge returns the generation it already
     * created instead of creating (and billing) a second one.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<array-key, mixed> The generation object.
     *
     * @throws PixelforgeException
     */
    public function createGeneration(array $parameters, string $idempotencyKey): array
    {
        return $this->send(fn (): Response => $this->request()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('/generations', $parameters));
    }

    /**
     * GET /v1/generations/{id}.
     *
     * @return array<array-key, mixed> The generation object.
     *
     * @throws PixelforgeException
     */
    public function retrieveGeneration(string $id): array
    {
        return $this->send(fn (): Response => $this->request()->get('/generations/'.rawurlencode($id)));
    }

    /**
     * GET /v1/usage: what Pixelforge billed this API key, per UTC day (dates are inclusive).
     *
     * @return array<array-key, mixed>
     *
     * @throws PixelforgeException
     */
    public function usage(string $startDate, string $endDate): array
    {
        return $this->send(fn (): Response => $this->request()->get('/usage', [
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]));
    }

    /**
     * Check a webhook's Pixelforge-Signature header: "t=<unix timestamp>,v1=<signature>",
     * where the signature is the hex HMAC-SHA256 of "<timestamp>.<raw body>".
     *
     * It must be given the raw request body, exactly as received.
     */
    public function isValidWebhookSignature(string $payload, string $signatureHeader): bool
    {
        $secret = config('pixelforge.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            return false;
        }

        $parts = [];

        foreach (explode(',', $signatureHeader) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $parts[trim($key)] = trim($value);
        }

        $timestamp = (int) ($parts['t'] ?? 0);
        $expected = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);

        if (! hash_equals($expected, $parts['v1'] ?? '')) {
            return false;
        }

        return abs(time() - $timestamp) <= config('pixelforge.webhook_tolerance_seconds');
    }

    private function request(bool $authenticated = true): PendingRequest
    {
        $request = Http::baseUrl(config('pixelforge.base_url'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(config('pixelforge.timeout_seconds'));

        return $authenticated ? $request->withToken((string) config('pixelforge.api_key')) : $request;
    }

    /**
     * @param  callable(): Response  $send
     * @return array<array-key, mixed>
     *
     * @throws PixelforgeException
     */
    private function send(callable $send): array
    {
        try {
            $response = $send();
        } catch (ConnectionException $exception) {
            throw new PixelforgeException(0, 'connection_error', 'Pixelforge could not be reached: '.$exception->getMessage());
        }

        $body = $response->json();

        if ($response->successful() && is_array($body)) {
            return $body;
        }

        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $retryAfter = $response->header('Retry-After');

        throw new PixelforgeException(
            $response->status(),
            is_string($error['code'] ?? null) ? $error['code'] : 'unexpected_response',
            is_string($error['message'] ?? null) ? $error['message'] : 'Pixelforge returned an unexpected response.',
            is_numeric($retryAfter) ? (int) $retryAfter : null,
        );
    }
}
