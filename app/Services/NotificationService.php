<?php

namespace App\Services;

use App\Jobs\SendTelegramNotification;
use App\Models\Membership;
use App\Models\Notification;
use App\Models\NotificationPref;
use App\Models\Tenant;
use App\Models\User;
use App\Support\MemberAccess;
use App\Support\NotificationEvents;
use App\Support\TenantSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The core of the notifications (spec §15.7): a domain event turns into the
 * rows of `notifications` for the recipients — the users with the right of
 * the event catalog (§15.2), the linked Telegram and the subscription not
 * «off». The messages themselves are sent by the queue worker, never in the
 * request (§15.7.3).
 */
class NotificationService
{
    /** Quiet hours (§15.4): the instant messages wait until the morning. */
    public const QUIET_FROM_HOUR = 21;

    public const QUIET_TO_HOUR = 8;

    /** The hour of the morning digest and of the scheduled reminders. */
    public const MORNING_HOUR = 9;

    public function __construct(
        protected TenantSettings $settings,
        protected NotificationPrefsService $prefs,
    ) {}

    /**
     * One domain event → the rows for the recipients. The dedup key keeps
     * the event idempotent (§15.7): a row with the same key that is not
     * failed suppresses the second message.
     *
     * @param  array<string, mixed>  $payload  the data for the template
     * @param  User|null  $recipient  the personal recipient (the assignee) —
     *                                his right may be the 'own' scope
     * @param  bool  $audience  the audience with the 'all' scope gets it too
     *                          (the change of the status — yes, the personal
     *                          task of the assignee — no)
     * @return int how many rows are created
     */
    public function notify(
        Tenant $tenant,
        string $eventCode,
        array $payload = [],
        ?string $dedupKey = null,
        ?string $url = null,
        ?User $recipient = null,
        bool $financial = false,
        bool $audience = true,
    ): int {
        if (! NotificationEvents::exists($eventCode) || $this->isDuplicate($dedupKey)) {
            return 0;
        }

        $payload['url'] = $url;
        $financial = $financial || NotificationEvents::isFinancial($eventCode);

        $created = 0;

        foreach ($this->recipients($tenant, $eventCode, $recipient, $financial, $audience) as $user) {
            $created += $this->createFor($tenant, $user, $eventCode, $payload, $dedupKey, $financial);
        }

        return $created;
    }

    /**
     * The morning digest (spec §15.2): one message for everyone, the money
     * («выручка, прибыль за вчера») goes only to the users with a financial
     * right (§15.1.4) — the others get the digest without the money. The
     * scheduler creates it at the local morning of the workspace, so the row
     * is due at once.
     *
     * @param  array<string, mixed>  $payload  the digest without the money
     * @param  array<string, mixed>  $financialPayload  the same digest with the money
     */
    public function notifyDigest(Tenant $tenant, array $payload, array $financialPayload, ?string $dedupKey = null): int
    {
        $created = 0;

        foreach ($this->recipients($tenant, NotificationEvents::DIGEST_DAILY, null, financial: false) as $user) {
            $financial = $this->isFinancialMember($user, $tenant);

            $created += $this->createDigestRow(
                $tenant,
                $user,
                $financial ? $financialPayload + $payload : $payload,
                $dedupKey,
                $financial,
            );
        }

        return $created;
    }

    /**
     * Dispatch the jobs of the notifications that are due: the scheduler
     * command runs it every minute, the instant ones leave in the request
     * that created them.
     */
    public function dispatchDue(): int
    {
        $due = Notification::query()
            ->where('status', Notification::STATUS_PENDING)
            ->where('scheduled_at', '<=', now())
            ->get();

        foreach ($due as $notification) {
            $this->dispatch($notification);
        }

        return $due->count();
    }

    /**
     * The recipients: the members with the right of the event (any of the
     * rights of the catalog, the 'all' scope), the linked Telegram and the
     * subscription not «off». The financial messages go only to the users
     * with a financial right (§15.1.4).
     */
    protected function recipients(Tenant $tenant, string $eventCode, ?User $recipient, bool $financial, bool $audience = true): Collection
    {
        $permissions = NotificationEvents::permissions($eventCode);

        return $this->membersOf($tenant)
            ->filter(function (User $user) use ($tenant, $permissions, $recipient, $financial, $audience, $eventCode) {
                // The audience gets the event with the 'all' scope; the
                // personal recipient (the assignee) is allowed with any
                // non-null scope — but only of the events of his right.
                $scopes = collect($permissions)->map(
                    fn (string $code) => MemberAccess::scopeFor($user, $tenant->id, $code),
                );

                $granted = ($audience && $scopes->contains(fn (?string $scope) => $scope === 'all'))
                    || ($recipient !== null && (int) $recipient->id === (int) $user->id && $scopes->contains(fn (?string $scope) => $scope !== null));

                if ($permissions === []) {
                    $granted = $audience || $recipient !== null;
                }

                if (! $granted) {
                    return false;
                }

                if ($financial && ! $this->isFinancialMember($user, $tenant)) {
                    return false;
                }

                return $this->prefs->modeFor($user, $tenant, $eventCode) !== NotificationPref::MODE_OFF;
            })
            ->values();
    }

    /**
     * The users of the workspace with the Telegram linked and the active
     * membership (the invited ones do not get anything yet).
     */
    protected function membersOf(Tenant $tenant): Collection
    {
        return $tenant->memberships()
            ->where('status', Membership::STATUS_ACTIVE)
            ->with('role.rolePermissions')
            ->get()
            ->map(fn (Membership $membership) => $membership->user)
            ->filter(fn (?User $user) => $user !== null && $user->telegram_chat_id !== null)
            ->values();
    }

    protected function isFinancialMember(User $user, Tenant $tenant): bool
    {
        return MemberAccess::allows($user, $tenant->id, 'finance.view_profit')
            || MemberAccess::allows($user, $tenant->id, 'products.view_cost');
    }

    /**
     * The row of one recipient: the status pending, the time of sending —
     * now, the morning after the quiet hours or the next digest (§15.2,
     * §15.4).
     */
    protected function createFor(
        Tenant $tenant,
        User $user,
        string $eventCode,
        array $payload,
        ?string $dedupKey,
        bool $financial,
    ): int {
        $payload[Notification::PAYLOAD_FINANCIAL] = $financial;
        $scheduledAt = $this->scheduleAt($tenant, $user, $eventCode);

        try {
            $notification = Notification::query()->create([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'event_code' => $eventCode,
                // Unique per recipient: the same event for several people.
                'dedup_key' => $dedupKey === null ? null : $dedupKey.':'.$user->id,
                'payload' => $payload,
                'status' => Notification::STATUS_PENDING,
                'scheduled_at' => $scheduledAt,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The key exists already: either a concurrent worker has created
            // this message (the uniqueness is the last line of the
            // idempotency), or the previous attempt failed — the failed row
            // is revived, it does not suppress the retry (§15.7).
            $notification = Notification::query()
                ->where('dedup_key', $dedupKey.':'.$user->id)
                ->where('status', Notification::STATUS_FAILED)
                ->first();

            if ($notification === null) {
                return 0;
            }

            $notification->update([
                'payload' => $payload,
                'status' => Notification::STATUS_PENDING,
                'scheduled_at' => $scheduledAt,
                'last_error' => null,
            ]);
        }

        if ($scheduledAt->lessThanOrEqualTo(now())) {
            $this->dispatch($notification);
        }

        return 1;
    }

    /**
     * The row of the digest: it is due at once — the scheduler created it at
     * the local morning of the workspace.
     */
    protected function createDigestRow(Tenant $tenant, User $user, array $payload, ?string $dedupKey, bool $financial): int
    {
        $payload[Notification::PAYLOAD_FINANCIAL] = $financial;

        try {
            $notification = Notification::query()->create([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'event_code' => NotificationEvents::DIGEST_DAILY,
                'dedup_key' => $dedupKey === null ? null : $dedupKey.':'.$user->id,
                'payload' => $payload,
                'status' => Notification::STATUS_PENDING,
                'scheduled_at' => $this->utc($this->settings->now($tenant)),
            ]);
        } catch (UniqueConstraintViolationException) {
            return 0;
        }

        $this->dispatch($notification);

        return 1;
    }

    /**
     * The sending time by the subscription mode of the user: the instant
     * ones leave immediately except during the quiet hours, the digest ones
     * wait for the next morning.
     */
    protected function scheduleAt(Tenant $tenant, User $user, string $eventCode): Carbon
    {
        $now = $this->settings->now($tenant);

        $morning = $this->prefs->modeFor($user, $tenant, $eventCode) === NotificationPref::MODE_DIGEST
            ? $this->nextMorning($now)
            : $this->exitQuietHours($now);

        return $this->utc($morning);
    }

    /**
     * Quiet hours 21:00–08:00 of the workspace time zone (§15.4): the
     * message is moved to 08:00 of the next local morning.
     */
    public function exitQuietHours(Carbon $now): Carbon
    {
        $hour = (int) $now->format('G');

        if ($hour < self::QUIET_TO_HOUR) {
            return $now->copy()->startOfDay()->setHour(self::QUIET_TO_HOUR);
        }

        if ($hour >= self::QUIET_FROM_HOUR) {
            return $now->copy()->addDay()->startOfDay()->setHour(self::QUIET_TO_HOUR);
        }

        return $now;
    }

    /** The next local morning hour (09:00): today, when it has not passed. */
    public function nextMorning(Carbon $now, int $hour = self::MORNING_HOUR): Carbon
    {
        $morning = $now->copy()->startOfDay()->setHour($hour);

        return $morning->greaterThanOrEqualTo($now) ? $morning : $morning->addDay();
    }

    /**
     * True when a not-failed notification with the key exists: the repeated
     * event does not send the second message (§15.7 idempotency). The key of
     * the row is the event key plus the recipient.
     */
    protected function isDuplicate(?string $dedupKey): bool
    {
        if ($dedupKey === null) {
            return false;
        }

        return Notification::query()
            ->where('dedup_key', 'like', $dedupKey.'%')
            ->where('status', '!=', Notification::STATUS_FAILED)
            ->exists();
    }

    /**
     * The scheduler may run twice within the same minute: the short lock
     * keeps the double dispatch from sending the message twice. The retries
     * of the worker come back later than the lock lives.
     */
    protected function dispatch(Notification $notification): void
    {
        if (! Cache::add('notification:dispatched:'.$notification->id, true, 10)) {
            return;
        }

        // The job starts only after the transaction of the event is committed.
        SendTelegramNotification::dispatch($notification->id)->afterCommit();
    }

    /** The dates go into the base in the time zone of the application. */
    protected function utc(Carbon $date): Carbon
    {
        return $date->copy()->timezone(config('app.timezone'));
    }
}
