<?php

namespace Tests\Feature\Tenancy;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantContextTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Stand-in for a future tenant-scoped business table.
     */
    private function scopedModel(): string
    {
        return get_class(new class extends Model
        {
            use BelongsToTenant;

            protected $table = 'memberships';

            protected $guarded = [];
        });
    }

    public function test_scope_filters_rows_by_current_tenant(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->memberships()->createMany([
            ['tenant_id' => $tenantA->id, 'status' => 'active'],
            ['tenant_id' => $tenantB->id, 'status' => 'invited'],
        ]);

        app(TenantContext::class)->set($tenantA);

        $this->assertSame([$tenantA->id], $this->scopedModel()::query()->pluck('tenant_id')->all());
    }

    public function test_scope_does_not_filter_rows_without_context(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->memberships()->createMany([
            ['tenant_id' => $tenantA->id, 'status' => 'active'],
            ['tenant_id' => $tenantB->id, 'status' => 'active'],
        ]);

        $this->assertCount(2, $this->scopedModel()::query()->get());
    }

    public function test_creating_model_gets_tenant_id_from_context(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create();

        app(TenantContext::class)->set($tenant);

        $row = $this->scopedModel()::create(['user_id' => $user->id, 'status' => 'active']);

        $this->assertSame($tenant->id, $row->tenant_id);
    }
}
