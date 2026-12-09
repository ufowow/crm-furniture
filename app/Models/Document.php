<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Generated document of an order (spec §4.3, §8.5): the PDF stays on the
 * storage disk, `sent_at` is a stub of the delivery to the client (see
 * DECISIONS).
 */
class Document extends Model
{
    use BelongsToTenant;

    /**
     * Human-readable number prefixes by document type.
     *
     * @var array<string, string>
     */
    public const NUMBER_PREFIXES = [
        DocumentTemplate::TYPE_INVOICE => 'СЧ',
        DocumentTemplate::TYPE_ACT => 'АКТ',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'order_id',
        'template_id',
        'type',
        'number',
        'generated_at',
        'file_path',
        'sent_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'generated_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class)->withTrashed();
    }

    /**
     * Prefix of the type: СЧ for an invoice, АКТ for an act.
     */
    public static function numberPrefix(string $type): string
    {
        return self::NUMBER_PREFIXES[$type] ?? mb_strtoupper(mb_substr($type, 0, 3));
    }
}
