<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of the product composition (spec §4.2, addendum №1 §1.3): a
 * material or an operation with its quantity. Exactly one of material_id and
 * operation_id is filled. The tenant comes through the product.
 */
class ProductLine extends Model
{
    public const TYPE_MATERIAL = 'material';

    public const TYPE_OPERATION = 'operation';

    protected $table = 'product_lines';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'line_type',
        'material_id',
        'operation_id',
        'qty',
        'position',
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
            'position' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(Operation::class);
    }
}
