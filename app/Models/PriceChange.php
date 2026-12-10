<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An entry of the price journal (spec §4.3, addendum №1 §2.4): the old and
 * the new price of a material or an operation, who and when changed it and
 * why (by hand or by a receipt). The journal is read-only — nothing edits it.
 */
class PriceChange extends Model
{
    use BelongsToTenant;

    public const ENTITY_MATERIAL = 'material';

    public const ENTITY_OPERATION = 'operation';

    /** The price was changed by hand (stock.edit / operations.edit). */
    public const SOURCE_MANUAL = 'manual';

    /** The price follows the last purchase of the receipt (spec §5 rule 9). */
    public const SOURCE_RECEIPT = 'receipt';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'entity_type',
        'entity_id',
        'old_price',
        'new_price',
        'source',
        'changed_at',
        'changed_by',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'old_price' => 'integer',
            'new_price' => 'integer',
            'changed_at' => 'datetime',
        ];
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
