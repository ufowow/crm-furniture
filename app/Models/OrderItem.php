<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Position of an order: the sale price and the plan of the cost are frozen at
 * creation (spec §4.3, §5 rule 1); the fact is written later, by the write-off
 * trigger (addendum №1 §2.3).
 */
class OrderItem extends Model
{
    use BelongsToTenant;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'order_id',
        'product_id',
        'qty',
        'unit_price',
        'plan_lines',
        'plan_cost',
        'plan_materials_cost',
        'plan_operations_cost',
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
            'plan_lines' => 'array',
            'plan_cost' => 'integer',
            'plan_materials_cost' => 'integer',
            'plan_operations_cost' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function costFacts(): HasMany
    {
        return $this->hasMany(OrderCostFact::class);
    }
}
