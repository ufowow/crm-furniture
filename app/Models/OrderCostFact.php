<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of the order fact (spec §4.3, addendum №1 §2.3): what really left
 * the workshop, with the copies of the name, the unit and the price of the
 * moment of recording. Created by the write-off trigger (source `writeoff`),
 * corrected by hand with `orders.edit_fact`.
 */
class OrderCostFact extends Model
{
    use BelongsToTenant;

    /** Recorded automatically by the write-off trigger. */
    public const SOURCE_WRITEOFF = 'writeoff';

    /** Corrected by a human (the source of the row does not change, see DECISIONS). */
    public const SOURCE_MANUAL = 'manual';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'order_id',
        'order_item_id',
        'line_type',
        'ref_id',
        'name',
        'unit',
        'qty',
        'unit_price',
        'amount',
        'source',
        'recorded_at',
        'recorded_by',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'unit_price' => 'integer',
            'amount' => 'integer',
            'recorded_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
