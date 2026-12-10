<?php

namespace App\Services\Telegram;

use RuntimeException;

/**
 * An error of the Telegram Bot API (spec §15.7): the worker marks the
 * notification failed with the message and schedules the retry.
 */
class TelegramTransportException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        /** The seconds Telegram asks to wait before the retry (HTTP 429). */
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    /** True when Telegram reports «bot was blocked by the user» (§15.5.4). */
    public function isForbidden(): bool
    {
        return $this->statusCode === 403;
    }

    /** 5xx and 429 are retried, the other answers are not. */
    public function isRetryable(): bool
    {
        return $this->statusCode === 429 || $this->statusCode >= 500;
    }
}
