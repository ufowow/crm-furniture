<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\OperationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An operation of the tech card (spec §4.2, addendum №1 §1): a reference like
 * a material, but without stock. Its price is financial data (addendum №1
 * §1.7) and leaves the server only with the matching rights.
 */
class Operation extends Model
{
    /** @use HasFactory<OperationFactory> */
    use BelongsToTenant, HasFactory, SoftDeletes;

    /** The work is done by the workshop itself. */
    public const KIND_INTERNAL = 'internal';

    /** The work is outsourced to a contractor. */
    public const KIND_EXTERNAL = 'external';

    /** The system operation of the work hours (addendum №1 §1.4). */
    public const WORK_NAME = 'Работа';

    public const WORK_UNIT = 'ч';

    /**
     * The keyword of the system operation in the sample compositions of the
     * industry presets: the hours of work are always the «Работа» line.
     */
    public const SYSTEM_LINE = 'work';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'name',
        'unit',
        'price',
        'kind',
        'note',
        'is_active',
        'is_system',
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
            'price' => 'integer',
            'is_active' => 'boolean',
            'is_system' => 'boolean',
            'custom_fields' => 'array',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ProductLine::class);
    }
}
