<?php

namespace App\Support;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

/**
 * Scope of a member for a permission outside of the HTTP request: the queue
 * worker, the scheduler and the bot resolve the rights directly by the role
 * of the membership (the Gate resolves them through TenantContext, see
 * AppServiceProvider). The owner role is always allowed (spec §6.2).
 */
class MemberAccess
{
    /** 'all', 'own' or null when the permission is not granted. */
    public static function scope(?Role $role, string $code): ?string
    {
        if ($role === null) {
            return null;
        }

        return $role->is_owner ? Permission::SCOPE_ALL : $role->scopeFor($code);
    }

    public static function scopeFor(User $user, int $tenantId, string $code): ?string
    {
        return self::scope($user->roleInTenant($tenantId), $code);
    }

    /** The permission is granted at least with the 'own' scope. */
    public static function allows(User $user, int $tenantId, string $code): bool
    {
        return self::scopeFor($user, $tenantId, $code) !== null;
    }
}
