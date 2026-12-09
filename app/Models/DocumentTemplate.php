<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Template of a workspace document: HTML with {{...}} placeholders
 * (spec §4.3), rendered without executing any PHP/Blade (see DECISIONS).
 */
class DocumentTemplate extends Model
{
    use BelongsToTenant, SoftDeletes;

    public const TYPE_INVOICE = 'invoice';

    public const TYPE_ACT = 'act';

    /**
     * Russian labels of the types for the screens (spec §7: a workshop of
     * metalworking gets an invoice and an act).
     *
     * @var array<string, string>
     */
    public const TYPE_LABELS = [
        self::TYPE_INVOICE => 'Счёт',
        self::TYPE_ACT => 'Акт',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'type',
        'name',
        'body',
        'is_default',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }
}
