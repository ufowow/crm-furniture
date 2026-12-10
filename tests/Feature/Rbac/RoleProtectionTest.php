<?php

namespace Tests\Feature\Rbac;

use App\Models\Role;
use App\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

class RoleProtectionTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_system_preset_cannot_be_updated(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $manager = $this->roleByName($tenant, 'Менеджер');

        $this->actAsMember($user, $tenant)
            ->patchJson("/roles/{$manager->id}", [
                'name' => 'Свой менеджер',
                'permissions' => ['orders.view' => 'all'],
            ])
            ->assertForbidden();

        $this->actAsMember($user, $tenant)
            ->deleteJson("/roles/{$manager->id}")
            ->assertForbidden();

        $this->assertTrue($manager->fresh()->is_system);
    }

    public function test_system_preset_cannot_be_updated_via_service(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $manager = $this->roleByName($tenant, 'Менеджер');

        $this->expectException(ValidationException::class);

        app(RoleService::class)->update($manager, 'Свой менеджер', ['orders.view' => 'all']);
    }

    public function test_owner_role_cannot_be_deleted_or_lose_permissions(): void
    {
        [$user, $tenant, $ownerRole] = $this->createWorkspace();

        $this->actAsMember($user, $tenant)
            ->deleteJson("/roles/{$ownerRole->id}")
            ->assertForbidden();

        $this->actAsMember($user, $tenant)
            ->patchJson("/roles/{$ownerRole->id}", [
                'name' => 'Владелец',
                'permissions' => ['orders.view' => 'all'],
            ])
            ->assertForbidden();

        $this->assertNull($ownerRole->fresh()->deleted_at);
        $this->assertCount(30, $ownerRole->fresh()->rolePermissions()->get());
    }

    public function test_owner_role_cannot_be_deleted_via_service(): void
    {
        [$user, $tenant, $ownerRole] = $this->createWorkspace();

        $this->expectException(ValidationException::class);

        app(RoleService::class)->delete($ownerRole);
    }

    public function test_cannot_take_owner_role_from_the_last_owner(): void
    {
        [$user, $tenant, $ownerRole] = $this->createWorkspace();
        $manager = $this->roleByName($tenant, 'Менеджер');
        $membership = $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->actAsMember($user, $tenant)
            ->patchJson("/employees/{$membership->id}", ['role_id' => $manager->id])
            ->assertJsonValidationErrorFor('role_id');

        $this->assertSame($ownerRole->id, $membership->fresh()->role_id);
    }

    public function test_owner_can_give_up_ownership_when_another_owner_exists(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $ownerRole = $this->roleByName($tenant, 'Владелец');
        $manager = $this->roleByName($tenant, 'Менеджер');

        $secondOwner = $this->addMember($tenant, $ownerRole);
        $membership = $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->actAsMember($user, $tenant)
            ->patchJson("/employees/{$membership->id}", ['role_id' => $manager->id])
            ->assertOk();

        $this->assertSame($manager->id, $membership->fresh()->role_id);
        $this->assertTrue($secondOwner->memberships()->where('tenant_id', $tenant->id)->first()->role->is_owner);
    }

    public function test_deleting_regular_role_detaches_members(): void
    {
        [$user, $tenant, $ownerRole] = $this->createWorkspace();

        $role = app(RoleService::class)->copy($this->roleByName($tenant, 'Менеджер'), 'Младший менеджер');
        $member = $this->addMember($tenant, $role);

        $this->actAsMember($user, $tenant)
            ->deleteJson("/roles/{$role->id}")
            ->assertOk();

        $this->assertTrue(Role::withTrashed()->findOrFail($role->id)->trashed());
        $this->assertNull($member->memberships()->where('tenant_id', $tenant->id)->first()->role_id);
        $this->assertSame($ownerRole->id, $user->memberships()->where('tenant_id', $tenant->id)->first()->role_id);
    }

    public function test_role_of_another_workspace_is_not_reachable(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        [$otherUser, $otherTenant] = $this->createWorkspace();
        $foreignRole = $this->roleByName($otherTenant, 'Менеджер');

        $this->actAsMember($user, $tenant)
            ->patchJson("/roles/{$foreignRole->id}", ['name' => 'Взлом', 'permissions' => []])
            ->assertNotFound();

        $this->actAsMember($user, $tenant)
            ->deleteJson("/roles/{$foreignRole->id}")
            ->assertNotFound();

        $this->assertFalse($foreignRole->fresh()->trashed());
        $this->assertSame('Менеджер', $foreignRole->fresh()->name);
    }
}
