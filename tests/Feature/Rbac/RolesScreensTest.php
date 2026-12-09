<?php

namespace Tests\Feature\Rbac;

use App\Models\Membership;
use App\Models\Role;
use App\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

class RolesScreensTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_owner_sees_roles_and_employees_screens(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $member = $this->addMember($tenant, null);

        $this->actAsMember($user, $tenant)
            ->get('/roles')
            ->assertOk()
            ->assertSee('Роли')
            ->assertSee('Пресет')
            ->assertSee('Создать')
            ->assertSee('Копировать')
            ->assertSee('Исполнитель')
            ->assertSee('name="granted[', false);

        $this->actAsMember($user, $tenant)
            ->get('/employees')
            ->assertOk()
            ->assertSee('Сотрудники')
            ->assertSee('Пригласить')
            ->assertSee($member->email)
            ->assertSee('name="role_id"', false)
            ->assertSee('name="_method"', false);
    }

    public function test_users_manage_without_roles_manage_sees_roles_read_only(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $role = app(RoleService::class)->create($tenant, 'HR', ['users.manage' => 'all']);
        $member = $this->addMember($tenant, $role);

        $this->actAsMember($member, $tenant)
            ->get('/roles')
            ->assertOk()
            ->assertDontSee('granted[', false)
            ->assertDontSee('Копировать')
            ->assertDontSee('Создать');
    }

    public function test_member_without_permissions_gets_forbidden_on_both_screens(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $worker = $this->roleByName($tenant, 'Исполнитель');
        $member = $this->addMember($tenant, $worker);

        $this->actAsMember($member, $tenant)->get('/roles')->assertForbidden();
        $this->actAsMember($member, $tenant)->get('/employees')->assertForbidden();
    }

    public function test_system_preset_and_owner_role_open_read_only(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $manager = $this->roleByName($tenant, 'Менеджер');
        $owner = $this->roleByName($tenant, 'Владелец');

        $this->actAsMember($user, $tenant)
            ->get("/roles?edit={$manager->id}")
            ->assertOk()
            ->assertSee($manager->name)
            ->assertSee('Системный пресет доступен только для просмотра')
            ->assertDontSee('granted[', false);

        $this->actAsMember($user, $tenant)
            ->get("/roles?edit={$owner->id}")
            ->assertOk()
            ->assertSee('Роль владельца всегда имеет все права')
            ->assertDontSee('granted[', false);
    }

    public function test_role_is_created_from_html_form(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $this->actAsMember($user, $tenant)->get('/roles?create=1');

        $this->actAsMember($user, $tenant)
            ->post('/roles', [
                'name' => 'Монтажник',
                'granted' => ['stock.view' => '1', 'orders.view' => '1'],
                'permissions' => ['orders.view' => 'own'],
            ])
            ->assertRedirect('/roles')
            ->assertSessionHas('success');

        $role = Role::query()->where('tenant_id', $tenant->id)->where('name', 'Монтажник')->firstOrFail();

        // Checkbox enables a permission, the radio sets its scope (all by default).
        $this->assertSame(['orders.view' => 'own', 'stock.view' => 'all'], $role->permissions());
    }

    public function test_html_form_validation_errors_come_back_to_the_screen(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $this->actAsMember($user, $tenant)->get('/roles?create=1');

        $this->actAsMember($user, $tenant)
            ->post('/roles', ['name' => 'Владелец', 'granted' => []])
            ->assertRedirect('/roles?create=1')
            ->assertSessionHasErrors('name');
    }

    public function test_preset_is_copied_from_html_form(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $manager = $this->roleByName($tenant, 'Менеджер');

        $this->actAsMember($user, $tenant)->get('/roles');

        $this->actAsMember($user, $tenant)
            ->post("/roles/{$manager->id}/copy", ['name' => 'Менеджер 2'])
            ->assertRedirect('/roles')
            ->assertSessionHas('success');

        $copy = Role::query()->where('tenant_id', $tenant->id)->where('name', 'Менеджер 2')->firstOrFail();

        $this->assertSame($manager->id, $copy->based_on_preset);
        $this->assertFalse($copy->is_system);
        $this->assertSame($manager->permissions(), $copy->permissions());
    }

    public function test_role_is_assigned_to_member_from_html_form(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $manager = $this->roleByName($tenant, 'Менеджер');
        $member = $this->addMember($tenant, null);
        $membership = $member->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->actAsMember($user, $tenant)->get('/employees');

        $this->actAsMember($user, $tenant)
            ->patch("/employees/{$membership->id}", ['role_id' => $manager->id])
            ->assertRedirect('/employees')
            ->assertSessionHas('success');

        $this->assertSame($manager->id, $membership->fresh()->role_id);
    }

    public function test_invitation_from_employees_screen_shows_the_invite_link(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $worker = $this->roleByName($tenant, 'Исполнитель');

        $this->actAsMember($user, $tenant)->get('/employees');

        $this->actAsMember($user, $tenant)
            ->post('/tenant/invitations', ['email' => 'new@example.com', 'role_id' => $worker->id])
            ->assertRedirect('/employees')
            ->assertSessionHas('invite_url');

        $membership = Membership::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', Membership::STATUS_INVITED)
            ->firstOrFail();
        $this->assertSame($worker->id, $membership->role_id);

        $this->actAsMember($user, $tenant)
            ->get('/employees')
            ->assertOk()
            ->assertSee('Приглашение создано')
            ->assertSee('/invite/', false)
            ->assertSee('Скопировать');
    }
}
