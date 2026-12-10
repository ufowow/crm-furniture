<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\NotificationDigestService;
use App\Services\NotificationService;
use App\Support\TenantSettings;
use Illuminate\Console\Command;

/**
 * The scheduler tick of the notifications (spec §15.7.4): every minute —
 * the morning block of the workspaces whose local time is 09:00, and the
 * dispatch of the notifications that are due (the digests of the stock, the
 * quiet hours). The dedup keys keep the same morning quiet.
 */
class DispatchNotificationsCommand extends Command
{
    /** The morning block runs within the first minutes of the local 09:00. */
    protected const MORNING_WINDOW_MINUTES = 5;

    protected $signature = 'notifications:dispatch';

    protected $description = 'Send the due notifications and create the morning digests (spec §15.7.4)';

    public function handle(
        NotificationService $notifications,
        NotificationDigestService $digests,
        TenantSettings $settings,
    ): int {
        $now = now();

        foreach (Tenant::query()->get() as $tenant) {
            $local = $settings->now($tenant);

            if ((int) $local->format('G') === NotificationService::MORNING_HOUR
                && (int) $local->format('i') < self::MORNING_WINDOW_MINUTES) {
                $digests->dispatchMorning($tenant);
            }
        }

        $dispatched = $notifications->dispatchDue();

        $this->info("Notifications due: {$dispatched}.");

        return self::SUCCESS;
    }
}
