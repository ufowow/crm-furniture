<?php

namespace App\Support;

use App\Models\Membership;
use App\Models\Role;
use App\Models\Tenant;

class TenantContext
{
    protected ?Tenant $tenant = null;

    protected ?Role $role = null;

    public function set(Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    /**
     * Remember the active tenant together with the member's role for permission checks.
     */
    public function setMembership(Membership $membership): void
    {
        $this->tenant = $membership->tenant;
        $this->role = $membership->role;
    }

    public function forget(): void
    {
        $this->tenant = null;
        $this->role = null;
    }

    public function tenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function tenantId(): ?int
    {
        return $this->tenant?->id;
    }

    public function role(): ?Role
    {
        return $this->role;
    }

    public function setRole(?Role $role): void
    {
        $this->role = $role;
    }
}
