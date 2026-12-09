<?php

namespace App\Policies;

use App\Models\Role;
use App\Models\User;

class RolePolicy
{
    /**
     * System presets are read-only, they can only be copied (spec §6.2).
     */
    public function update(User $user, Role $role): bool
    {
        return ! $role->is_system;
    }

    /**
     * The owner role is protected: it cannot be deleted (spec §6.2, criterion 11.6).
     */
    public function delete(User $user, Role $role): bool
    {
        return ! $role->is_system && ! $role->is_owner;
    }
}
