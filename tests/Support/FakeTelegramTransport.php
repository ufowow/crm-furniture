<?php

namespace Tests\Support;

use App\Services\Telegram\TelegramTransport;
use App\Services\Telegram\TelegramTransportException;

/**
 * The fake of the transport (the tests bind it instead of the HTTP one):
 * the messages are collected, the error of the next sending is set by hand.
 */
class FakeTelegramTransport implements TelegramTransport
{
    /** @var list<array{chat_id: string, html: string}> */
    public array $sent = [];

    /** The error of the next send (null — the send succeeds). */
    public ?TelegramTransportException $nextError = null;

    public function send(string $chatId, string $html): void
    {
        if ($this->nextError !== null) {
            $error = $this->nextError;
            $this->nextError = null;

            throw $error;
        }

        $this->sent[] = ['chat_id' => $chatId, 'html' => $html];
    }

    /** @return list<string> the texts sent to the chat */
    public function to(string $chatId): array
    {
        return array_values(array_map(
            fn (array $message) => $message['html'],
            array_filter($this->sent, fn (array $message) => $message['chat_id'] === $chatId),
        ));
    }

    public function count(): int
    {
        return count($this->sent);
    }
}
