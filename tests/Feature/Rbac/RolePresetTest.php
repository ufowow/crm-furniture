<?php

namespace Tests\Feature\Rbac;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RoleService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

class RolePresetTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_creating_workspace_creates_five_system_presets(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post('/tenants', ['name' => 'Мастерская А', 'industry_preset' => 'metalworking']);

        $tenant = Tenant::query()->where('name', 'Мастерская А')->firstOrFail();
        $roles = $tenant->roles()->orderBy('id')->get();

        $this->assertSame(
            ['Владелец', 'Менеджер', 'Исполнитель', 'Кладовщик', 'Бухгалтер'],
            $roles->pluck('name')->all(),
        );
        $this->assertSame([true, true, true, true, true], $roles->pluck('is_system')->all());
        $this->assertSame([true, false, false, false, false], $roles->pluck('is_owner')->all());
    }

    public function test_creator_of_workspace_becomes_owner(): void
    {
        [$user, $tenant, $ownerRole] = $this->createWorkspace();

        $membership = $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->assertSame($ownerRole->id, $membership->role_id);
        $this->assertTrue($membership->role->is_owner);
    }

    public function test_owner_preset_grants_every_permission_with_scope_all(): void
    {
        [$user, $tenant, $ownerRole] = $this->createWorkspace();

        $this->assertEqualsCanonicalizing(
            array_fill_keys(PermissionCatalog::codes(), 'all'),
            $ownerRole->permissions(),
        );
        $this->assertCount(27, $ownerRole->rolePermissions);
    }

    public function test_worker_preset_uses_own_scope(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $worker = $this->roleByName($tenant, 'Исполнитель');

        $this->assertEqualsCanonicalizing([
            'orders.view' => 'own',
            'orders.change_status' => 'own',
            'tasks.view' => 'own',
            'tasks.take' => 'own',
            'tasks.complete' => 'own',
        ], $worker->permissions());
        $this->assertTrue($worker->is_system);
    }

    public function test_manager_preset_has_no_cost_permissions(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $manager = $this->roleByName($tenant, 'Менеджер');

        $permissions = $manager->permissions();

        $this->assertSame('all', $permissions['orders.view']);
        $this->assertSame('all', $permissions['tasks.assign']);
        $this->assertSame('all', $permissions['documents.send']);
        $this->assertArrayNotHasKey('finance.view_cost', $permissions);
        $this->assertArrayNotHasKey('finance.view_profit', $permissions);
        $this->assertArrayNotHasKey('products.view_cost', $permissions);
        $this->assertArrayNotHasKey('roles.manage', $permissions);
    }

    public function test_storekeeper_and_accountant_presets(): void
    {
        [, $tenant] = $this->createWorkspace();

        $storekeeper = $this->roleByName($tenant, 'Кладовщик');
        $accountant = $this->roleByName($tenant, 'Бухгалтер');

        $this->assertEqualsCanonicalizing([
            'orders.view' => 'all',
            'stock.view' => 'all',
            'stock.edit' => 'all',
            'stock.receive' => 'all',
        ], $storekeeper->permissions());

        $accountantPermissions = $accountant->permissions();
        $this->assertSame('all', $accountantPermissions['finance.reports']);
        $this->assertSame('all', $accountantPermissions['finance.view_cost']);
        $this->assertArrayNotHasKey('orders.create', $accountantPermissions);
        $this->assertArrayNotHasKey('stock.edit', $accountantPermissions);
    }

    public function test_copying_preset_creates_editable_role_based_on_it(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $manager = $this->roleByName($tenant, 'Менеджер');

        $copy = app(RoleService::class)->copy($manager, 'Старший менеджер');

        $this->assertFalse($copy->is_system);
        $this->assertFalse($copy->is_owner);
        $this->assertSame($manager->id, $copy->based_on_preset);
        $this->assertSame($manager->permissions(), $copy->permissions());
        $this->assertNotSame($manager->id, $copy->id);
    }

    public function test_copy_via_endpoint_is_editable_and_keeps_source_permissions(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $storekeeper = $this->roleByName($tenant, 'Кладовщик');

        $response = $this->actAsMember($user, $tenant)
            ->postJson("/roles/{$storekeeper->id}/copy", ['name' => 'Снабженец']);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Снабженец')
            ->assertJsonPath('data.is_system', false)
            ->assertJsonPath('data.based_on_preset', $storekeeper->id);

        $this->assertEqualsCanonicalizing(
            ['orders.view' => 'all', 'stock.view' => 'all', 'stock.edit' => 'all', 'stock.receive' => 'all'],
            $response->json('data.permissions'),
        );

        $copy = Role::query()->findOrFail($response->json('data.id'));
        $this->assertSame($storekeeper->permissions(), $copy->permissions());

        // The copy is editable, unlike the preset it was based on.
        $this->actAsMember($user, $tenant)
            ->patchJson("/roles/{$copy->id}", [
                'name' => 'Снабженец 2',
                'permissions' => ['stock.view' => 'all'],
            ])
            ->assertOk()
            ->assertJsonPath('data.permissions', ['stock.view' => 'all']);
    }
}
