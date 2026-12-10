<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\TenantContext;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'telegram_chat_id',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'memberships')
            ->using(Membership::class)
            ->withPivot('status', 'role_id')
            ->withTimestamps();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * The one-time tokens of the bot linking (spec §15.5).
     */
    public function linkTokens(): HasMany
    {
        return $this->hasMany(TelegramLinkToken::class);
    }

    /**
     * Role of the user in the given tenant (null for members without a role).
     */
    public function roleInTenant(int $tenantId): ?Role
    {
        return $this->memberships()
            ->where('tenant_id', $tenantId)
            ->with('role.rolePermissions')
            ->first()
            ?->role;
    }

    /**
     * Role of the user in the currently active tenant (see TenantContext).
     */
    public function currentRole(): ?Role
    {
        $tenantId = app(TenantContext::class)->tenantId();

        return $tenantId === null ? null : $this->roleInTenant($tenantId);
    }

    /**
     * True when the user's current role is the owner role.
     */
    public function isOwner(): bool
    {
        return (bool) (app(TenantContext::class)->role() ?? $this->currentRole())?->is_owner;
    }

    /**
     * Scope ('all'|'own') granted for a permission code in the current
     * workspace, null when it is not granted — the same role resolution the
     * Gate uses (see AppServiceProvider).
     */
    public function scopeFor(string $ability): ?string
    {
        return (app(TenantContext::class)->role() ?? $this->currentRole())?->scopeFor($ability);
    }

    /**
     * Cost, purchase price and margin fields are visible only with
     * finance.view_cost or products.view_cost (spec §6.3).
     */
    public function fieldsCostVisible(): bool
    {
        return $this->allowsAny('finance.view_cost', 'products.view_cost');
    }

    /**
     * Profit fields are visible only with finance.view_profit (spec §6.3).
     */
    public function profitVisible(): bool
    {
        return $this->allows('finance.view_profit');
    }

    protected function allows(string $ability): bool
    {
        return app(Gate::class)->forUser($this)->allows($ability);
    }

    protected function allowsAny(string ...$abilities): bool
    {
        foreach ($abilities as $ability) {
            if ($this->allows($ability)) {
                return true;
            }
        }

        return false;
    }
}
