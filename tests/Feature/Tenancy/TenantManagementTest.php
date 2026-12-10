<?php

namespace Tests\Feature\Tenancy;

use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_tenant_and_it_becomes_active(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/tenants', [
            'name' => 'Мастерская А',
            'industry_preset' => 'metalworking',
        ]);

        $tenant = Tenant::query()->where('name', 'Мастерская А')->first();

        $this->assertNotNull($tenant);
        $this->assertSame('metalworking', $tenant->industry_preset);
        $this->assertSame('starter', $tenant->plan);

        $membership = $user->memberships()->first();
        $this->assertNotNull($membership);
        $this->assertSame($tenant->id, $membership->tenant_id);
        $this->assertTrue($membership->role->is_owner);
        $this->assertSame('active', $membership->status);

        $this->assertSame($tenant->id, app(TenantContext::class)->tenantId());
        $this->assertSame($tenant->id, session('tenant_id'));
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_user_cannot_switch_to_tenant_without_membership(): void
    {
        $user = User::factory()->create();
        $tenant = Tenant::factory()->create();

        $response = $this->actingAs($user)->post(route('tenant.switch', $tenant));

        $response->assertForbidden();
        $this->assertNull(app(TenantContext::class)->tenantId());
        $this->assertNull(session('tenant_id'));
    }

    public function test_member_can_switch_tenant(): void
    {
        $user = User::factory()->create();
        $tenant = Tenant::factory()->create();
        $user->memberships()->create(['tenant_id' => $tenant->id, 'status' => 'active']);

        $response = $this->actingAs($user)->post(route('tenant.switch', $tenant));

        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertSame($tenant->id, session('tenant_id'));
        $this->assertSame($tenant->id, app(TenantContext::class)->tenantId());
    }

    public function test_dashboard_redirects_to_create_when_user_has_no_tenant(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertRedirect(route('tenants.create', absolute: false));
    }

    public function test_dashboard_selects_single_membership_automatically(): void
    {
        $user = User::factory()->create();
        $tenant = Tenant::factory()->create();
        $user->memberships()->create(['tenant_id' => $tenant->id, 'status' => 'active']);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $response->assertSee('Заказов пока нет');
        $this->assertSame($tenant->id, session('tenant_id'));
        $this->assertSame($tenant->id, app(TenantContext::class)->tenantId());
    }

    public function test_dashboard_redirects_to_selection_when_user_has_several_tenants(): void
    {
        $user = User::factory()->create();
        foreach (Tenant::factory()->count(2)->create() as $tenant) {
            $user->memberships()->create(['tenant_id' => $tenant->id, 'status' => 'active']);
        }

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertRedirect(route('tenant.select', absolute: false));
    }
}
