<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\CustomFieldDefFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Definition of a custom field (spec §4.4): which field the workspace added
 * to which entity. The values live in the `custom_fields` JSONB of the
 * entity; this row only describes the field.
 */
class CustomFieldDef extends Model
{
    /** @use HasFactory<CustomFieldDefFactory> */
    use BelongsToTenant, HasFactory;

    public const ENTITY_CLIENT = 'client';

    public const ENTITY_ASSET = 'asset';

    public const ENTITY_PRODUCT = 'product';

    public const ENTITY_ORDER = 'order';

    public const ENTITY_MATERIAL = 'material';

    public const TYPE_TEXT = 'text';

    public const TYPE_NUMBER = 'number';

    public const TYPE_SELECT = 'select';

    public const TYPE_DATE = 'date';

    public const TYPE_BOOL = 'bool';

    /** The human names of the types for the screens. */
    public const TYPE_LABELS = [
        self::TYPE_TEXT => 'Текст',
        self::TYPE_NUMBER => 'Число',
        self::TYPE_SELECT => 'Список',
        self::TYPE_DATE => 'Дата',
        self::TYPE_BOOL => 'Флажок',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'entity',
        'key',
        'label',
        'type',
        'options',
        'required',
        'position',
        'is_active',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'options' => 'array',
            'required' => 'boolean',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
