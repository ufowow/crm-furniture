<?php

namespace Tests\Feature\Rbac;

use App\Models\Tenant;
use App\Models\User;
use App\Services\RoleService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

class FinanceVisibilityTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_member_without_finance_permissions_sees_no_costs_or_profit(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $worker = $this->roleByName($tenant, 'Исполнитель');
        $member = $this->addMember($tenant, $worker);

        $this->setContext($member, $tenant);

        $this->assertFalse($member->fieldsCostVisible());
        $this->assertFalse($member->profitVisible());
    }

    public function test_products_view_cost_reveals_costs_but_not_profit(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $role = app(RoleService::class)->create($tenant, 'Технолог', ['products.view_cost' => 'all']);
        $member = $this->addMember($tenant, $role);

        $this->setContext($member, $tenant);

        $this->assertTrue($member->fieldsCostVisible());
        $this->assertFalse($member->profitVisible());
    }

    public function test_finance_view_profit_reveals_profit(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $role = app(RoleService::class)->create($tenant, 'Аналитик', ['finance.view_profit' => 'all']);
        $member = $this->addMember($tenant, $role);

        $this->setContext($member, $tenant);

        $this->assertTrue($member->profitVisible());
        $this->assertFalse($member->fieldsCostVisible());
    }

    public function test_finance_view_cost_reveals_costs(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $role = app(RoleService::class)->create($tenant, 'Сметчик', ['finance.view_cost' => 'all']);
        $member = $this->addMember($tenant, $role);

        $this->setContext($member, $tenant);

        $this->assertTrue($member->fieldsCostVisible());
    }

    public function test_owner_sees_costs_and_profit(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $this->setContext($user, $tenant);

        $this->assertTrue($user->fieldsCostVisible());
        $this->assertTrue($user->profitVisible());
    }

    private function setContext(User $user, Tenant $tenant): void
    {
        $membership = $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail();

        app(TenantContext::class)->setMembership($membership);
    }
}
