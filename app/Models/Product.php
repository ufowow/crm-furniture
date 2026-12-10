<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use BelongsToTenant, HasFactory, SoftDeletes;

    /** The price follows the cost by the markup (spec §5). */
    public const PRICE_MODE_AUTO = 'auto';

    /** The sale price is set by hand in fixed_price (spec §4.2). */
    public const PRICE_MODE_FIXED = 'fixed';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'name',
        'description',
        'photo_path',
        'price_mode',
        'fixed_price',
        'markup_percent',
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
            'fixed_price' => 'integer',
            'markup_percent' => 'decimal:2',
            'custom_fields' => 'array',
        ];
    }

    /**
     * Composition of the product (spec §4.2, addendum №1 §1.3): material and
     * operation lines in the card order.
     */
    public function lines(): HasMany
    {
        return $this->hasMany(ProductLine::class)->orderBy('position');
    }

    public function materialLines(): HasMany
    {
        return $this->lines()->where('line_type', ProductLine::TYPE_MATERIAL);
    }

    public function operationLines(): HasMany
    {
        return $this->lines()->where('line_type', ProductLine::TYPE_OPERATION);
    }
}
