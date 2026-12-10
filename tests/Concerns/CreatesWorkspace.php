<?php

namespace Tests\Concerns;

use App\Models\Membership;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DocumentTemplateService;
use App\Services\OrderStatusService;
use App\Services\RoleService;
use App\Support\TenantContext;

trait CreatesWorkspace
{
    /**
     * Workspace with the five role presets, the default order statuses and
     * the default document templates (as when created through the screen);
     * the user is its owner.
     *
     * @return array{0: User, 1: Tenant, 2: Role}
     */
    protected function createWorkspace(?User $user = null): array
    {
        $user ??= User::factory()->create();
        $tenant = Tenant::factory()->create();
        app(RoleService::class)->createPresets($tenant);
        app(OrderStatusService::class)->createDefaults($tenant);
        app(DocumentTemplateService::class)->createDefaults($tenant);

        $ownerRole = $tenant->roles()->where('is_owner', true)->firstOrFail();

        $user->memberships()->create([
            'tenant_id' => $tenant->id,
            'role_id' => $ownerRole->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        return [$user, $tenant, $ownerRole];
    }

    protected function addMember(Tenant $tenant, ?Role $role = null, string $status = Membership::STATUS_ACTIVE): User
    {
        $user = User::factory()->create();
        $user->memberships()->create([
            'tenant_id' => $tenant->id,
            'role_id' => $role?->id,
            'status' => $status,
        ]);

        return $user;
    }

    protected function roleByName(Tenant $tenant, string $name): Role
    {
        return $tenant->roles()->where('name', $name)->firstOrFail();
    }

    /**
     * A member with his own role of the given permissions (code => scope) —
     * for the combinations the role presets do not cover.
     *
     * @param  array<string, string>  $permissions
     */
    protected function memberWithRole(Tenant $tenant, array $permissions): User
    {
        $role = app(RoleService::class)->create($tenant, 'Роль '.fake()->unique()->word(), $permissions);

        return $this->addMember($tenant, $role);
    }

    protected function actAsMember(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)->withSession(['tenant_id' => $tenant->id]);
    }

    /**
     * The tenant context for direct service calls outside of HTTP requests.
     */
    protected function setTenantContext(User $user, Tenant $tenant): static
    {
        app(TenantContext::class)->setMembership(
            $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail(),
        );

        return $this;
    }
}
