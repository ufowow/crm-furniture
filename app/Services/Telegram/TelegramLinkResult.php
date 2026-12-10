<?php

namespace App\Services\Telegram;

use App\Models\User;

/**
 * The outcome of the one-time token (spec §15.5): the bot greets the user
 * or explains why the link does not work.
 */
class TelegramLinkResult
{
    public const LINKED = 'linked';

    public const INVALID = 'invalid';

    public const EXPIRED = 'expired';

    public const USED = 'used';

    public function __construct(
        public readonly string $status,
        public readonly ?User $user = null,
    ) {}
}
