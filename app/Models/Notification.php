<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One queued message for one recipient (spec §15.7). The tenant is set
 * explicitly: the rows are read by the queue worker and the scheduler
 * without the workspace context.
 */
class Notification extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    /** The payload key that marks the message as a financial one (§15.1.4). */
    public const PAYLOAD_FINANCIAL = '_financial';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'event_code',
        'dedup_key',
        'payload',
        'status',
        'scheduled_at',
        'sent_at',
        'attempts',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The message carries money (margin, profit): it goes only to the users
     * with a financial right (spec §15.1.4).
     */
    public function isFinancial(): bool
    {
        return (bool) ($this->payload[self::PAYLOAD_FINANCIAL] ?? false);
    }
}
