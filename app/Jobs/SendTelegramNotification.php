<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Models\NotificationPref;
use App\Models\User;
use App\Services\NotificationPrefsService;
use App\Services\Telegram\MessageRenderer;
use App\Services\Telegram\TelegramTransport;
use App\Services\Telegram\TelegramTransportException;
use App\Support\MemberAccess;
use App\Support\NotificationEvents;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * The worker of one notification (spec §15.7.3): the rights and the
 * subscription are checked once more at the moment of sending (§15.1.3 —
 * the role could change), the message goes to the transport, the failures
 * come back to the queue with a delay.
 */
class SendTelegramNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** The retries of the transport errors (spec §15.7): 3 in total. */
    public const MAX_ATTEMPTS = 3;

    /** Not more than one message per second to one chat (spec §15.7). */
    protected const PER_CHAT_PAUSE = 1.0;

    public function __construct(public int $notificationId) {}

    public function handle(
        TelegramTransport $transport,
        MessageRenderer $renderer,
        NotificationPrefsService $prefs,
    ): void {
        $notification = Notification::query()->find($this->notificationId);

        if ($notification === null || $notification->status !== Notification::STATUS_PENDING) {
            return;
        }

        $user = $notification->user;

        // The second check (§15.1.3): the right or the subscription could
        // change between the creation and the sending.
        if ($user === null || $user->telegram_chat_id === null || ! $this->stillAllowed($notification, $user, $prefs)) {
            $notification->update(['status' => Notification::STATUS_SKIPPED]);

            return;
        }

        try {
            $this->throttle($user->telegram_chat_id);
            $transport->send((string) $user->telegram_chat_id, $renderer->render($notification));
        } catch (TelegramTransportException $error) {
            $this->handleError($notification, $user, $error);

            return;
        }

        $notification->update([
            'status' => Notification::STATUS_SENT,
            'sent_at' => now(),
            'attempts' => $notification->attempts + 1,
            'last_error' => null,
        ]);
    }

    /**
     * The right of the event and the subscription mode of the user at the
     * moment of the sending (spec §15.1.3).
     */
    protected function stillAllowed(Notification $notification, User $user, NotificationPrefsService $prefs): bool
    {
        $permissions = NotificationEvents::permissions($notification->event_code);

        $granted = collect($permissions)->contains(
            fn (string $code) => MemberAccess::allows($user, $notification->tenant_id, $code),
        );

        if (! $granted) {
            return false;
        }

        if ($notification->isFinancial()) {
            $granted = MemberAccess::allows($user, $notification->tenant_id, 'finance.view_profit')
                || MemberAccess::allows($user, $notification->tenant_id, 'products.view_cost');
        }

        return $granted
            && $prefs->modeFor($user, $notification->tenant, $notification->event_code) !== NotificationPref::MODE_OFF;
    }

    /**
     * 403 — the bot is blocked by the user: the chat is unlinked (§15.5.4).
     * 429 and 5xx come back to the queue with a delay (the `retry_after` of
     * Telegram or the exponential one), the third attempt marks the
     * notification failed with the reason.
     */
    protected function handleError(Notification $notification, User $user, TelegramTransportException $error): void
    {
        $notification->increment('attempts');
        $notification->update(['last_error' => $error->getMessage()]);

        if ($error->isForbidden()) {
            $user->update(['telegram_chat_id' => null]);
            $notification->update(['status' => Notification::STATUS_FAILED]);

            return;
        }

        if (! $error->isRetryable() || $notification->attempts >= self::MAX_ATTEMPTS) {
            $notification->update(['status' => Notification::STATUS_FAILED]);

            return;
        }

        $this->release($this->retryDelay($notification->attempts, $error->retryAfter));
    }

    /** The exponential delay of the retry: 15, 30, 60 seconds. */
    protected function retryDelay(int $attempts, ?int $retryAfter): int
    {
        return $retryAfter ?? 15 * 2 ** ($attempts - 1);
    }

    /**
     * Not more than one message per second to one chat (spec §15.7): a
     * simple pause of the worker, without a rate limiter.
     */
    protected function throttle(string $chatId): void
    {
        $key = 'telegram:last-send:'.$chatId;
        $last = Cache::get($key);

        if (is_numeric($last)) {
            $remaining = self::PER_CHAT_PAUSE - (microtime(true) - (float) $last);

            if ($remaining > 0) {
                usleep((int) ceil($remaining * 1_000_000));
            }
        }

        Cache::put($key, microtime(true), 5);
    }
}
