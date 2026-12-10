<?php

namespace App\Services\Telegram;

use App\Models\TelegramLinkToken;
use App\Models\User;

/**
 * The linking of the bot (spec §15.5): the cabinet issues a one-time token
 * (15 minutes, only the sha256 hash is stored), the user opens
 * «https://t.me/<bot>?start=<token>», the bot saves `users.telegram_chat_id`.
 * The login and the password are never asked in the chat.
 */
class TelegramLinkService
{
    public const TOKEN_TTL_MINUTES = 15;

    /** The length of the raw token (§15.5): 40 random characters. */
    public const TOKEN_LENGTH = 40;

    public function __construct(protected TelegramTransport $transport) {}

    /**
     * A fresh token of the user: the raw value goes only into the link, the
     * base keeps the hash.
     */
    public function issueToken(User $user): string
    {
        $token = bin2hex(random_bytes(self::TOKEN_LENGTH / 2));

        $user->linkTokens()->create([
            'token_hash' => $this->hash($token),
            'expires_at' => now()->addMinutes(self::TOKEN_TTL_MINUTES),
        ]);

        return $token;
    }

    /** The link of the cabinet; null — the bot username is not configured. */
    public function linkUrl(User $user): ?string
    {
        $bot = (string) config('services.telegram.bot_username');

        if ($bot === '') {
            return null;
        }

        return 'https://t.me/'.$bot.'?start='.$this->issueToken($user);
    }

    /**
     * The «/start <token>» of the bot: the token is found by the hash, not
     * expired and not used — the chat is linked, the token is burnt.
     */
    public function consume(string $rawToken, string $chatId): TelegramLinkResult
    {
        $record = TelegramLinkToken::query()
            ->where('token_hash', $this->hash($rawToken))
            ->first();

        if ($record === null) {
            return new TelegramLinkResult(TelegramLinkResult::INVALID);
        }

        if ($record->used_at !== null) {
            return new TelegramLinkResult(TelegramLinkResult::USED, $record->user);
        }

        if ($record->expires_at->isPast()) {
            return new TelegramLinkResult(TelegramLinkResult::EXPIRED, $record->user);
        }

        $record->update(['used_at' => now()]);
        $record->user->update(['telegram_chat_id' => $chatId]);

        return new TelegramLinkResult(TelegramLinkResult::LINKED, $record->user);
    }

    /** The unlinking: from the cabinet or by the «/stop» of the bot. */
    public function unlink(User $user): void
    {
        $user->update(['telegram_chat_id' => null]);
    }

    /**
     * The raw token is never stored (§15.5).
     */
    protected function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
