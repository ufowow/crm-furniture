<?php

namespace Tests\Feature\Rbac;

use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

class GateAccessTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_owner_is_allowed_everything(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $gate = $this->gateFor($user, $tenant);

        $this->assertTrue($gate->allows('orders.delete'));
        $this->assertTrue($gate->allows('settings.manage'));
        $this->assertTrue($gate->allows('finance.view_profit'));
        $this->assertTrue($user->isOwner());
    }

    public function test_scope_all_grants_permission_without_record(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $manager = $this->roleByName($tenant, 'Менеджер');
        $member = $this->addMember($tenant, $manager);

        $gate = $this->gateFor($member, $tenant);

        $this->assertTrue($gate->allows('orders.view'));
        $this->assertTrue($gate->allows('tasks.assign'));
    }

    public function test_scope_own_allows_only_own_records(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $worker = $this->roleByName($tenant, 'Исполнитель');
        $member = $this->addMember($tenant, $worker);

        $gate = $this->gateFor($member, $tenant);

        $ownOrder = $this->record(['created_by' => $member->id]);
        $foreignOrder = $this->record(['created_by' => 999999]);

        $this->assertTrue($gate->allows('orders.view', [$ownOrder]));
        $this->assertFalse($gate->allows('orders.view', [$foreignOrder]));

        // own scope without a record cannot be resolved — denied (spec §6.2).
        $this->assertFalse($gate->allows('orders.view'));

        // Permission not granted to the role.
        $this->assertFalse($gate->allows('orders.create'));
        $this->assertFalse($gate->allows('finance.view_cost'));
    }

    public function test_own_scope_checks_assignee_and_responsible(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $worker = $this->roleByName($tenant, 'Исполнитель');
        $member = $this->addMember($tenant, $worker);

        $gate = $this->gateFor($member, $tenant);

        $this->assertTrue($gate->allows('tasks.take', [$this->record(['assignee_id' => $member->id])]));
        $this->assertTrue($gate->allows('tasks.take', [$this->record(['user_id' => $member->id])]));
        $this->assertFalse($gate->allows('tasks.take', [$this->record(['assignee_id' => 999999])]));
    }

    public function test_member_without_role_has_no_permissions(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $member = $this->addMember($tenant, null);

        $gate = $this->gateFor($member, $tenant);

        $this->assertFalse($gate->allows('orders.view'));
        $this->assertFalse($gate->allows('users.manage'));
        $this->assertFalse($member->isOwner());
    }

    public function test_member_of_other_workspace_is_denied(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        [, $otherTenant] = $this->createWorkspace();
        $manager = $this->roleByName($tenant, 'Менеджер');
        $member = $this->addMember($tenant, $manager);

        // The member checks permissions of the workspace they do not belong to.
        app(TenantContext::class)->set($otherTenant);

        $this->assertFalse(app(Gate::class)->forUser($member)->allows('orders.view'));
        $this->assertFalse($member->isOwner());
    }

    public function test_gate_before_does_not_grant_non_catalog_abilities(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $gate = $this->gateFor($user, $tenant);

        $this->assertFalse($gate->allows('update-profile'));
        $this->assertFalse($gate->allows('totally-unknown-ability'));
    }

    public function test_permission_without_own_support_cannot_be_granted_with_own_scope(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $this->actAsMember($user, $tenant)
            ->postJson('/roles', [
                'name' => 'Своя роль',
                'permissions' => ['stock.view' => 'own'],
            ])
            ->assertJsonValidationErrorFor('permissions.stock.view');
    }

    /**
     * Stand-in for a future business record (order, task, document).
     */
    private function record(array $attributes): Model
    {
        return new class($attributes) extends Model
        {
            protected $guarded = [];
        };
    }

    private function gateFor(User $user, Tenant $tenant): Gate
    {
        $membership = Membership::query()
            ->where('user_id', $user->id)
            ->where('tenant_id', $tenant->id)
            ->with('role.rolePermissions')
            ->firstOrFail();

        app(TenantContext::class)->setMembership($membership);

        return app(Gate::class)->forUser($user);
    }
}
