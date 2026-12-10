<?php

namespace App\Services;

use App\Models\NotificationPref;
use App\Models\Tenant;
use App\Models\User;
use App\Support\NotificationEvents;

/**
 * The subscription modes of the events (spec §15.4): instant, digest or off.
 * A missing row means the default of the event catalog (§15.2). The user
 * changes the modes in the cabinet (the screen — stage 8B) and via the API.
 */
class NotificationPrefsService
{
    public function modeFor(User $user, Tenant $tenant, string $eventCode): string
    {
        $pref = NotificationPref::query()
            ->where('user_id', $user->id)
            ->where('tenant_id', $tenant->id)
            ->where('event_code', $eventCode)
            ->first();

        return $pref?->mode ?? NotificationEvents::mode($eventCode);
    }

    /**
     * Saves the mode of one event; the unknown event or mode is rejected.
     */
    public function set(User $user, Tenant $tenant, string $eventCode, string $mode): NotificationPref
    {
        return NotificationPref::query()->updateOrCreate([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'event_code' => $eventCode,
        ], ['mode' => $mode]);
    }

    /**
     * The modes of all the catalog events of the workspace — for the cabinet
     * screen: the defaults of the catalog and the saved choices.
     *
     * @return array<string, string>
     */
    public function allFor(User $user, Tenant $tenant): array
    {
        $saved = NotificationPref::query()
            ->where('user_id', $user->id)
            ->where('tenant_id', $tenant->id)
            ->pluck('mode', 'event_code');

        $modes = [];

        foreach (array_keys(NotificationEvents::all()) as $eventCode) {
            $modes[$eventCode] = $saved[$eventCode] ?? NotificationEvents::mode($eventCode);
        }

        return $modes;
    }
}
