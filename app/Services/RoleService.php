<?php

namespace App\Services;

use App\Models\Membership;
use App\Models\Role;
use App\Models\Tenant;
use App\Support\AuditLogger;
use App\Support\PermissionCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RoleService
{
    public function __construct(
        protected AuditLogger $audit,
        protected LimitService $limits,
    ) {}

    /**
     * Role presets created with every new workspace (spec §6.4).
     * null permissions = all catalog permissions with scope 'all'.
     *
     * @return array<int, array{name: string, is_owner: bool, permissions: array<string, string>|null}>
     */
    public static function presets(): array
    {
        return [
            ['name' => 'Владелец', 'is_owner' => true, 'permissions' => null],
            ['name' => 'Менеджер', 'is_owner' => false, 'permissions' => [
                'orders.view' => 'all',
                'orders.create' => 'all',
                'orders.edit' => 'all',
                'orders.delete' => 'all',
                'orders.change_status' => 'all',
                'tasks.assign' => 'all',
                'clients.view' => 'all',
                'clients.edit' => 'all',
                'products.view' => 'all',
                'products.edit' => 'all',
                'operations.view' => 'all',
                'operations.edit' => 'all',
                'documents.view' => 'all',
                'documents.generate' => 'all',
                'documents.send' => 'all',
            ]],
            ['name' => 'Исполнитель', 'is_owner' => false, 'permissions' => [
                'orders.view' => 'own',
                'orders.change_status' => 'own',
                'tasks.view' => 'own',
                'tasks.take' => 'own',
                'tasks.complete' => 'own',
            ]],
            ['name' => 'Кладовщик', 'is_owner' => false, 'permissions' => [
                'orders.view' => 'all',
                'stock.view' => 'all',
                'stock.edit' => 'all',
                'stock.receive' => 'all',
            ]],
            ['name' => 'Бухгалтер', 'is_owner' => false, 'permissions' => [
                'orders.view' => 'all',
                'documents.view' => 'all',
                'finance.view_cost' => 'all',
                'finance.view_profit' => 'all',
                'finance.reports' => 'all',
            ]],
        ];
    }

    /**
     * Create the five system role presets for a new workspace.
     *
     * @return list<Role>
     */
    public function createPresets(Tenant $tenant): array
    {
        return DB::transaction(function () use ($tenant): array {
            $roles = [];

            foreach (self::presets() as $preset) {
                $roles[] = $this->store(
                    $tenant,
                    $preset['name'],
                    $this->resolvePresetPermissions($preset['permissions']),
                    isOwner: $preset['is_owner'],
                    isSystem: true,
                );
            }

            return $roles;
        });
    }

    /**
     * Create a regular (editable) role. The own roles are a feature of the
     * «Цех» tariff (spec §10) — the check comes from the config of limits.
     *
     * @param  array<string, string>  $permissions  code => scope
     */
    public function create(Tenant $tenant, string $name, array $permissions): Role
    {
        $this->limits->assertAllowed($tenant, LimitService::CUSTOM_ROLES);

        $role = $this->store($tenant, $name, $permissions);

        $this->audit->log('role.created', 'role', $role->id, ['name' => $name, 'permissions' => $role->permissions()]);

        return $role;
    }

    /**
     * Copy a role: the copy is editable and remembers its source. A copy is
     * an own role as well — the same limit of the tariff.
     *
     * @param  array<string, string>|null  $permissions  null — copy the source permissions
     */
    public function copy(Role $source, string $name, ?array $permissions = null): Role
    {
        $this->limits->assertAllowed($source->tenant, LimitService::CUSTOM_ROLES);

        $role = $this->store($source->tenant, $name, $permissions ?? $source->permissions());
        $role->update(['based_on_preset' => $source->id]);

        $this->audit->log('role.copied', 'role', $role->id, [
            'based_on_preset' => $source->id,
            'name' => $name,
            'permissions' => $role->permissions(),
        ]);

        return $role;
    }

    /**
     * Update name and permissions of an editable role.
     *
     * @param  array<string, string>  $permissions  code => scope
     */
    public function update(Role $role, string $name, array $permissions): Role
    {
        $this->assertEditable($role);

        $old = ['name' => $role->name, 'permissions' => $role->permissions()];

        DB::transaction(function () use ($role, $name, $permissions): void {
            $role->update(['name' => $name]);
            $role->rolePermissions()->delete();
            $this->syncPermissions($role, $permissions);
        });

        $this->audit->log('role.updated', 'role', $role->id, [
            'name' => ['old' => $old['name'], 'new' => $name],
            'permissions' => ['old' => $old['permissions'], 'new' => $role->permissions()],
        ]);

        return $role;
    }

    /**
     * Delete an editable role, detaching its members.
     */
    public function delete(Role $role): void
    {
        $this->assertEditable($role);

        Membership::query()
            ->where('tenant_id', $role->tenant_id)
            ->where('role_id', $role->id)
            ->update(['role_id' => null]);

        $role->delete();

        $this->audit->log('role.deleted', 'role', $role->id, ['name' => $role->name]);
    }

    /**
     * Assign a role to a workspace member (null — no role yet).
     */
    public function assignToMembership(Membership $membership, ?Role $role): Membership
    {
        $old = $membership->role;

        if ($old?->is_owner && $role?->id !== $old->id) {
            $otherOwners = Membership::query()
                ->where('tenant_id', $membership->tenant_id)
                ->where('role_id', $old->id)
                ->whereKeyNot($membership->id)
                ->exists();

            if (! $otherOwners) {
                throw ValidationException::withMessages([
                    'role_id' => __('В мастерской должен остаться хотя бы один владелец.'),
                ]);
            }
        }

        $membership->update(['role_id' => $role?->id]);
        $membership->setRelation('role', $role);

        $this->audit->log('membership.role_assigned', 'membership', $membership->id, [
            'user_id' => $membership->user_id,
            'old_role' => $old?->name,
            'new_role' => $role?->name,
        ]);

        return $membership;
    }

    /**
     * System presets are read-only (spec §6.2), as is the owner role.
     */
    public function assertEditable(Role $role): void
    {
        if ($role->is_system) {
            throw ValidationException::withMessages([
                'role' => __('Системную роль изменить нельзя, создайте копию.'),
            ]);
        }
    }

    /**
     * @param  array<string, string>|null  $presetPermissions
     * @return array<string, string>
     */
    protected function resolvePresetPermissions(?array $presetPermissions): array
    {
        if ($presetPermissions !== null) {
            return $presetPermissions;
        }

        return array_fill_keys(PermissionCatalog::codes(), 'all');
    }

    /**
     * @param  array<string, string>  $permissions
     */
    protected function store(Tenant $tenant, string $name, array $permissions, bool $isOwner = false, bool $isSystem = false): Role
    {
        $role = $tenant->roles()->create([
            'name' => $name,
            'is_owner' => $isOwner,
            'is_system' => $isSystem,
        ]);

        return $this->syncPermissions($role, $permissions);
    }

    /**
     * @param  array<string, string>  $permissions
     */
    protected function syncPermissions(Role $role, array $permissions): Role
    {
        $role->rolePermissions()->createMany(array_map(
            fn (string $code, string $scope) => ['permission_code' => $code, 'scope' => $scope],
            array_keys($permissions),
            array_values($permissions),
        ));

        return $role->load('rolePermissions');
    }
}
