<?php

namespace Tests\Feature\Rbac;

use App\Models\Membership;
use App\Models\Role;
use App\Models\Tenant;
use App\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

class RolesApiTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_owner_sees_roles_and_permission_catalog(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $response = $this->actAsMember($user, $tenant)->getJson('/roles');

        $response->assertOk();
        $this->assertCount(5, $response->json('data'));
        $this->assertSame('Владелец', $response->json('data.0.name'));
        $this->assertTrue($response->json('data.0.is_owner'));
        $this->assertCount(27, $response->json('permissions'));
        $this->assertSame('Заказы', $response->json('modules.orders'));
    }

    public function test_member_without_roles_manage_cannot_use_role_endpoints(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $member = $this->addMember($tenant, null);
        $role = $this->roleByName($tenant, 'Менеджер');

        $this->actAsMember($member, $tenant)->getJson('/roles')->assertForbidden();
        $this->actAsMember($member, $tenant)->postJson('/roles', ['name' => 'Роль', 'permissions' => []])->assertForbidden();
        $this->actAsMember($member, $tenant)->postJson("/roles/{$role->id}/copy", ['name' => 'Копия'])->assertForbidden();
        $this->actAsMember($member, $tenant)->patchJson("/roles/{$role->id}", ['name' => 'Х', 'permissions' => []])->assertForbidden();
        $this->actAsMember($member, $tenant)->deleteJson("/roles/{$role->id}")->assertForbidden();
    }

    public function test_member_without_users_manage_cannot_use_employee_endpoints_or_invite(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $worker = $this->roleByName($tenant, 'Исполнитель');
        $member = $this->addMember($tenant, $worker);
        $membership = $member->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->actAsMember($member, $tenant)->getJson('/employees')->assertForbidden();
        $this->actAsMember($member, $tenant)->patchJson("/employees/{$membership->id}", ['role_id' => $worker->id])->assertForbidden();
        $this->actAsMember($member, $tenant)->postJson('/tenant/invitations', ['email' => 'new@example.com'])->assertForbidden();

        $this->assertSame(2, Membership::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_member_with_users_manage_can_invite(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $role = app(RoleService::class)->create($tenant, 'HR', ['users.manage' => 'all']);
        $member = $this->addMember($tenant, $role);

        $this->actAsMember($member, $tenant)
            ->postJson('/tenant/invitations', ['email' => 'new@example.com'])
            ->assertRedirect();

        $this->assertDatabaseHas('memberships', ['tenant_id' => $tenant->id, 'status' => 'invited']);
    }

    public function test_owner_can_create_and_update_role(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $response = $this->actAsMember($user, $tenant)->postJson('/roles', [
            'name' => 'Монтажник',
            'permissions' => [
                'stock.view' => 'all',
                'orders.view' => 'own',
                'orders.create' => null,
                'stock.edit' => '',
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Монтажник')
            ->assertJsonPath('data.is_system', false);

        // Unknown codes are rejected, empty values mean "not granted".
        $this->assertSame(
            ['orders.view' => 'own', 'stock.view' => 'all'],
            $response->json('data.permissions'),
        );

        $role = Role::query()->findOrFail($response->json('data.id'));

        $this->actAsMember($user, $tenant)
            ->patchJson("/roles/{$role->id}", [
                'name' => 'Монтажник 2',
                'permissions' => ['stock.view' => 'all'],
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Монтажник 2')
            ->assertJsonPath('data.permissions', ['stock.view' => 'all']);
    }

    public function test_role_name_must_be_unique_in_workspace(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $this->actAsMember($user, $tenant)
            ->postJson('/roles', ['name' => 'Менеджер', 'permissions' => []])
            ->assertJsonValidationErrorFor('name');

        $this->actAsMember($user, $tenant)
            ->postJson('/roles', ['name' => '', 'permissions' => []])
            ->assertJsonValidationErrorFor('name');

        $this->actAsMember($user, $tenant)
            ->postJson('/roles', ['name' => 'Роль', 'permissions' => ['unknown.permission' => 'all']])
            ->assertJsonValidationErrorFor('permissions.unknown.permission');
    }

    public function test_owner_sees_members_with_roles_and_assigns_role(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $worker = $this->roleByName($tenant, 'Исполнитель');
        $manager = $this->roleByName($tenant, 'Менеджер');
        $member = $this->addMember($tenant, $worker);
        $membership = $member->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        $response = $this->actAsMember($user, $tenant)->getJson('/employees');

        $response->assertOk();
        $this->assertCount(2, $response->json('data'));
        $this->assertSame($member->id, $response->json('data.1.user.id'));
        $this->assertSame('Исполнитель', $response->json('data.1.role.name'));

        $this->actAsMember($user, $tenant)
            ->patchJson("/employees/{$membership->id}", ['role_id' => $manager->id])
            ->assertOk()
            ->assertJsonPath('data.role.name', 'Менеджер');

        $this->assertSame($manager->id, $membership->fresh()->role_id);
    }

    public function test_role_can_be_cleared_from_member(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $role = app(RoleService::class)->copy($this->roleByName($tenant, 'Менеджер'), 'Помощник');
        $member = $this->addMember($tenant, $role);
        $membership = $member->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->actAsMember($user, $tenant)
            ->patchJson("/employees/{$membership->id}", ['role_id' => null])
            ->assertOk()
            ->assertJsonPath('data.role', null);

        $this->assertNull($membership->fresh()->role_id);
    }

    public function test_role_of_other_workspace_is_rejected_on_assignment(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        [, $otherTenant] = $this->createWorkspace();
        $member = $this->addMember($tenant, null);
        $membership = $member->memberships()->where('tenant_id', $tenant->id)->firstOrFail();
        $foreignRole = $this->roleByName($otherTenant, 'Менеджер');

        $this->actAsMember($user, $tenant)
            ->patchJson("/employees/{$membership->id}", ['role_id' => $foreignRole->id])
            ->assertJsonValidationErrorFor('role_id');

        $this->assertNull($membership->fresh()->role_id);
    }

    public function test_user_manage_permission_is_enough_for_the_role_list(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $role = app(RoleService::class)->create($tenant, 'HR', ['users.manage' => 'all']);
        $member = $this->addMember($tenant, $role);

        $this->actAsMember($member, $tenant)->getJson('/roles')->assertOk();

        // Reading is allowed, managing roles is not.
        $this->actAsMember($member, $tenant)
            ->postJson('/roles', ['name' => 'Ещё роль', 'permissions' => []])
            ->assertForbidden();
    }

    private function roleByName(Tenant $tenant, string $name): Role
    {
        return $tenant->roles()->where('name', $name)->firstOrFail();
    }
}
