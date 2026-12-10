<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Order of the workspace with items frozen at creation (spec §4.3).
 */
class Order extends Model
{
    use BelongsToTenant, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'number',
        'client_id',
        'asset_id',
        'created_by',
        'status_id',
        'due_date',
        'prepayment',
        'assignee_id',
        'note',
        'custom_fields',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'prepayment' => 'integer',
            'custom_fields' => 'array',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(OrderStatus::class);
    }

    /**
     * The asset of service (spec §4.3): the car of an auto repair shop; null
     * for the industries without assets.
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * The fact rows of the order (spec §4.3, addendum №1 §2.3).
     */
    public function costFacts(): HasMany
    {
        return $this->hasMany(OrderCostFact::class);
    }

    /**
     * The material write-offs of the order (spec §5 rule 2); their
     * `unit_cost` is the material part of the fact.
     */
    public function writeoffMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class)
            ->where('reason', StockMovement::REASON_ORDER_WRITEOFF);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }
}
