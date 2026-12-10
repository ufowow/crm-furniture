<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Http;

/**
 * Telegram Bot API over the plain REST call `sendMessage` (spec §15.7): no
 * SDK, the built-in Http facade only. A missing token is a configuration
 * error — the worker marks the notification failed instead of losing it.
 */
class HttpTelegramTransport implements TelegramTransport
{
    public function send(string $chatId, string $html): void
    {
        $token = (string) config('services.telegram.bot_token');

        if ($token === '') {
            throw new TelegramTransportException(
                'TELEGRAM_BOT_TOKEN is not configured.',
                statusCode: 0,
            );
        }

        $response = Http::asJson()->post($this->url($token), [
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ]);

        $status = $response->status();

        if ($status === 200 && (bool) ($response->json('ok') ?? false)) {
            return;
        }

        throw new TelegramTransportException(
            (string) ($response->json('description') ?? "Telegram API error, HTTP {$status}."),
            statusCode: $status,
            retryAfter: $status === 429 ? $response->json('parameters.retry_after') : null,
        );
    }

    protected function url(string $token): string
    {
        return 'https://api.telegram.org/bot'.$token.'/sendMessage';
    }
}
