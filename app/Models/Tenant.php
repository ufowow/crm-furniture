<?php

namespace App\Models;

use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory, SoftDeletes;

    public const INDUSTRY_PRESETS = [
        'metalworking' => 'Металлообработка',
        'auto_repair' => 'Автомастерская',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'industry_preset',
        'plan',
        'settings',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'memberships')
            ->using(Membership::class)
            ->withPivot('status', 'role_id')
            ->withTimestamps();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class);
    }

    public function materials(): HasMany
    {
        return $this->hasMany(Material::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function operations(): HasMany
    {
        return $this->hasMany(Operation::class);
    }

    public function orderStatuses(): HasMany
    {
        return $this->hasMany(OrderStatus::class);
    }

    public function customFieldDefs(): HasMany
    {
        return $this->hasMany(CustomFieldDef::class);
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    /**
     * The industry name of a concept (spec §4.4): the entry of the
     * terminology dictionary in `settings`, or the fallback when the
     * dictionary has none.
     */
    public function term(string $key, string $fallback): string
    {
        $name = $this->settings['terminology'][$key] ?? null;

        return is_string($name) && $name !== '' ? $name : $fallback;
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function documentTemplates(): HasMany
    {
        return $this->hasMany(DocumentTemplate::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }
}
