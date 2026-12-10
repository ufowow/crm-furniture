<?php

namespace Tests\Feature\Tariffs;

use App\Models\Role;
use App\Services\LimitService;
use App\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The change of the tariff (spec §10): the owner switches it by hand in the
 * settings — without the payment for now (the open question of §14.5). The
 * validation of the value and the right `settings.manage`.
 */
class TariffChangeTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_the_owner_changes_the_tariff(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->patchJson('/settings/tariff', ['plan' => 'workshop'])
            ->assertOk()
            ->assertJsonPath('data.plan', 'workshop');

        $this->assertSame('workshop', $tenant->refresh()->plan);
    }

    public function test_the_unknown_plan_is_rejected(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->patchJson('/settings/tariff', ['plan' => 'enterprise'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('plan');

        $this->assertSame('ceh', $tenant->refresh()->plan);
    }

    public function test_the_member_without_settings_manage_is_forbidden(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $worker = $this->memberWithRole($tenant, ['orders.view' => 'all']);

        $this->actingAs($worker)->withSession(['tenant_id' => $tenant->id])
            ->patchJson('/settings/tariff', ['plan' => 'starter'])
            ->assertForbidden();

        $this->assertSame('ceh', $tenant->refresh()->plan);
    }

    public function test_the_lower_tariff_applies_the_limits_at_once(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $this->setTenantContext($owner, $tenant);

        // The custom role exists — «Старт» does not allow a new one.
        app(RoleService::class)->create($tenant, 'Роль своя', ['stock.view' => 'all']);

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->patchJson('/settings/tariff', ['plan' => 'starter'])
            ->assertOk();

        $limits = app(LimitService::class);
        $tenant = $tenant->refresh();

        $this->assertFalse($limits->check($tenant, LimitService::CUSTOM_ROLES));
        // The seat of the owner is occupied already — «Старт» is silent no more.
        $this->assertFalse($limits->check($tenant, LimitService::USERS));
    }
}
