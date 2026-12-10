<?php

namespace App\Services\Telegram;

/**
 * The way a message reaches Telegram (spec §15.7). The only implementation
 * is the Bot API HTTP call; the tests replace the binding with a fake
 * (the same pattern as CostingStrategy).
 */
interface TelegramTransport
{
    /**
     * Sends the HTML message to the chat. Throws when Telegram does not
     * accept it — the worker handles the retry.
     *
     * @throws TelegramTransportException
     */
    public function send(string $chatId, string $html): void;
}
