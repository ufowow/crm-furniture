<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The subscription mode of one event for one user of one workspace
 * (spec §15.4): instant | digest | off. When the row is absent, the default
 * of the event catalog (§15.2) applies.
 */
class NotificationPref extends Model
{
    public const MODE_INSTANT = 'instant';

    public const MODE_DIGEST = 'digest';

    public const MODE_OFF = 'off';

    protected $fillable = [
        'user_id',
        'tenant_id',
        'event_code',
        'mode',
    ];
}
