<?php

namespace Tests\Feature\Telegram;

use App\Models\TelegramLinkToken;
use App\Services\Telegram\TelegramLinkResult;
use App\Services\Telegram\TelegramLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The linking of the bot (spec §15.5): the one-time token of 40 characters
 * and 15 minutes, only the sha256 hash is kept, the reuse is rejected, the
 * link needs the username of the bot.
 */
class TelegramLinkTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_the_token_is_stored_as_a_hash_only(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $token = app(TelegramLinkService::class)->issueToken($owner);

        $this->assertSame(TelegramLinkService::TOKEN_LENGTH, strlen($token));

        // The base has the hash only — the raw value is not stored (§15.5).
        $record = TelegramLinkToken::query()->sole();

        $this->assertSame(hash('sha256', $token), $record->token_hash);
        $this->assertDatabaseMissing('telegram_link_tokens', ['token_hash' => $token]);
    }

    public function test_the_token_expires_in_fifteen_minutes(): void
    {
        [$owner] = $this->createWorkspace();

        app(TelegramLinkService::class)->issueToken($owner);

        $expiresAt = TelegramLinkToken::query()->sole()->expires_at;

        $this->assertSame(15, (int) round(now()->diffInMinutes($expiresAt, false)));
    }

    public function test_consume_links_the_chat_and_burns_the_token(): void
    {
        [$owner] = $this->createWorkspace();

        $service = app(TelegramLinkService::class);
        $token = $service->issueToken($owner);

        $result = $service->consume($token, '777');

        $this->assertSame(TelegramLinkResult::LINKED, $result->status);
        $this->assertSame($owner->id, $result->user->id);
        $this->assertSame('777', $owner->refresh()->telegram_chat_id);
        $this->assertNotNull(TelegramLinkToken::query()->sole()->used_at);

        // The second use is rejected (§15.5: the one-time token).
        $this->assertSame(TelegramLinkResult::USED, $service->consume($token, '888')->status);
        $this->assertSame('777', $owner->refresh()->telegram_chat_id);
    }

    public function test_consume_rejects_the_invalid_and_the_expired_token(): void
    {
        [$owner] = $this->createWorkspace();

        $service = app(TelegramLinkService::class);

        $this->assertSame(TelegramLinkResult::INVALID, $service->consume('no-such-token', '777')->status);
        $this->assertNull($owner->refresh()->telegram_chat_id);

        $token = $service->issueToken($owner);
        TelegramLinkToken::query()->update(['expires_at' => now()->subMinute()]);

        $this->assertSame(TelegramLinkResult::EXPIRED, $service->consume($token, '777')->status);
        $this->assertNull($owner->refresh()->telegram_chat_id);
    }

    public function test_unlink_clears_the_chat(): void
    {
        [$owner] = $this->createWorkspace();

        $service = app(TelegramLinkService::class);
        $token = $service->issueToken($owner);
        $service->consume($token, '777');

        $service->unlink($owner);

        $this->assertNull($owner->refresh()->telegram_chat_id);
    }

    public function test_link_url_needs_the_bot_username(): void
    {
        [$owner] = $this->createWorkspace();
        $service = app(TelegramLinkService::class);

        // Without the username of the bot the link is not built (§15.5).
        Config::set('services.telegram.bot_username', '');
        $this->assertNull($service->linkUrl($owner));

        Config::set('services.telegram.bot_username', 'ceh_uchet_bot');

        $url = $service->linkUrl($owner);

        $this->assertStringStartsWith('https://t.me/ceh_uchet_bot?start=', $url);
        $this->assertSame(40, strlen((string) substr($url, strlen('https://t.me/ceh_uchet_bot?start='))));
    }
}
