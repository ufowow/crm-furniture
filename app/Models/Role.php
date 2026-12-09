<?php

namespace App\Models;

use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Role extends Model
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'name',
        'is_system',
        'is_owner',
        'based_on_preset',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_owner' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function preset(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'based_on_preset');
    }

    public function rolePermissions(): HasMany
    {
        return $this->hasMany(RolePermission::class)->orderBy('permission_code');
    }

    /**
     * Permission codes with their scope: [code => 'all'|'own'], sorted by code.
     *
     * @return array<string, string>
     */
    public function permissions(): array
    {
        return $this->rolePermissions
            ->mapWithKeys(fn (RolePermission $rolePermission) => [$rolePermission->permission_code => $rolePermission->scope])
            ->sortKeys()
            ->all();
    }

    /**
     * Scope granted for a permission code: 'all', 'own' or null when not granted.
     */
    public function scopeFor(string $permissionCode): ?string
    {
        return $this->rolePermissions
            ->firstWhere('permission_code', $permissionCode)
            ?->scope;
    }
}
