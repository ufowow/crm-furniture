<?php

namespace Tests\Feature\Rbac;

use App\Models\AuditLog;
use App\Services\RoleService;
use App\Support\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_permission_change_is_logged_with_diff(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $role = app(RoleService::class)->copy($this->roleByName($tenant, 'Менеджер'), 'Мой менеджер');
        $membership = $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        app(TenantContext::class)->setMembership($membership);
        $this->actingAs($user);

        app(RoleService::class)->update($role, 'Мой менеджер 2', [
            'orders.view' => 'all',
            'orders.edit' => 'own',
        ]);

        $entry = AuditLog::query()->where('action', 'role.updated')->firstOrFail();

        $this->assertSame($tenant->id, $entry->tenant_id);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('role', $entry->entity);
        $this->assertSame($role->id, $entry->entity_id);

        $permissions = $entry->diff['permissions'];
        $this->assertArrayHasKey('orders.view', $permissions['old']);
        $this->assertSame(['orders.edit' => 'own', 'orders.view' => 'all'], $permissions['new']);
        $this->assertSame('Мой менеджер', $entry->diff['name']['old']);
        $this->assertSame('Мой менеджер 2', $entry->diff['name']['new']);
    }

    public function test_member_role_change_is_logged(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $manager = $this->roleByName($tenant, 'Менеджер');
        $worker = $this->roleByName($tenant, 'Исполнитель');
        $member = $this->addMember($tenant, $worker);
        $membership = $member->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->actAsMember($user, $tenant);
        app(TenantContext::class)->setMembership(
            $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail(),
        );

        app(RoleService::class)->assignToMembership($membership, $manager);

        $entry = AuditLog::query()->where('action', 'membership.role_assigned')->firstOrFail();

        $this->assertSame($tenant->id, $entry->tenant_id);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('membership', $entry->entity);
        $this->assertSame($membership->id, $entry->entity_id);
        $this->assertSame('Исполнитель', $entry->diff['old_role']);
        $this->assertSame('Менеджер', $entry->diff['new_role']);
        $this->assertSame($member->id, $entry->diff['user_id']);
    }

    public function test_role_creation_and_deletion_are_logged(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $membership = $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        app(TenantContext::class)->setMembership($membership);
        $this->actingAs($user);

        $roles = app(RoleService::class);
        $role = $roles->create($tenant, 'Монтажник', ['stock.view' => 'all']);
        $roles->delete($role);

        $actions = AuditLog::query()->orderBy('id')->pluck('action')->all();

        $this->assertContains('role.created', $actions);
        $this->assertContains('role.deleted', $actions);
    }

    public function test_audit_logger_writes_current_tenant_and_user(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $membership = $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        app(TenantContext::class)->setMembership($membership);
        $this->actingAs($user);

        $entry = app(AuditLogger::class)->log('order.deleted', 'order', 42, ['number' => '12']);

        $this->assertSame($tenant->id, $entry->tenant_id);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertNotNull($entry->created_at);
        $this->assertArrayNotHasKey('updated_at', $entry->fresh()->getAttributes());
        $this->assertSame(['number' => '12'], $entry->diff);
    }
}
