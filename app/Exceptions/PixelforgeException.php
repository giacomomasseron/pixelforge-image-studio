<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Pixelforge answered with an error, or could not be reached at all.
 */
final class PixelforgeException extends RuntimeException
{
    /**
     * @param  int  $status  The HTTP status, or 0 when there was no response.
     * @param  string  $errorCode  Pixelforge's error code, e.g. "overloaded".
     * @param  int|null  $retryAfter  Seconds from the Retry-After header, if any.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    /**
     * Every slot is busy: nothing is wrong, the generation just has to wait its turn.
     */
    public function isConcurrencyLimit(): bool
    {
        return $this->errorCode === 'concurrency_limit_exceeded';
    }

    /**
     * Whether we can't tell if Pixelforge acted on the request.
     *
     * True when there was no response at all (a timeout, a dropped connection), or a
     * success or server error that isn't one of Pixelforge's documented answers. Every
     * documented error, including 503 "overloaded", says that nothing was created.
     */
    public function isAmbiguous(): bool
    {
        if ($this->status === 0) {
            return true;
        }

        return $this->errorCode === 'unexpected_response' && ($this->status < 400 || $this->status >= 500);
    }

    /**
     * Whether sending the same request again later can succeed.
     *
     * Rejections (a blocked prompt, a bad parameter, a spent daily quota, a bad key)
     * are final. Overloads, per-minute limits and unanswered requests are not.
     */
    public function isRetryable(): bool
    {
        if ($this->errorCode === 'daily_limit_exceeded') {
            return false;
        }

        return $this->isAmbiguous() || $this->status === 429 || $this->status >= 500;
    }
}
