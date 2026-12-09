<?php

namespace Tests\Feature\Catalog;

use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use App\Support\TenantSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

class TenantSettingsTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_defaults_are_used_when_the_workspace_has_no_settings(): void
    {
        $tenant = Tenant::factory()->create(['settings' => []]);
        $settings = app(TenantSettings::class);

        $this->assertSame(TenantSettings::DEFAULT_HOURLY_RATE, $settings->hourlyRate($tenant));
        $this->assertSame(TenantSettings::DEFAULT_OVERHEAD_PERCENT, $settings->overheadPercent($tenant));
        $this->assertSame(TenantSettings::DEFAULT_MARKUP_PERCENT, $settings->defaultMarkupPercent($tenant));
        $this->assertSame(TenantSettings::DEFAULT_LOW_MARGIN_THRESHOLD_PERCENT, $settings->lowMarginThresholdPercent($tenant));
        $this->assertSame(TenantSettings::DEFAULT_ROUNDING_STEP, $settings->roundingStep($tenant));
    }

    public function test_workspace_settings_override_the_defaults(): void
    {
        $tenant = Tenant::factory()->create(['settings' => [
            'hourly_rate' => 75000,
            'overhead_percent' => 15,
            'default_markup_percent' => 40,
            'low_margin_threshold_percent' => 25,
            'rounding_step' => 100,
        ]]);
        $settings = app(TenantSettings::class);

        $this->assertSame(75000, $settings->hourlyRate($tenant));
        $this->assertSame(15.0, $settings->overheadPercent($tenant));
        $this->assertSame(40.0, $settings->defaultMarkupPercent($tenant));
        $this->assertSame(25.0, $settings->lowMarginThresholdPercent($tenant));
        $this->assertSame(100, $settings->roundingStep($tenant));
    }

    public function test_a_setting_keeps_the_default_when_other_keys_are_set(): void
    {
        $tenant = Tenant::factory()->create(['settings' => ['hourly_rate' => 75000]]);

        $this->assertSame(75000, app(TenantSettings::class)->hourlyRate($tenant));
        $this->assertSame(TenantSettings::DEFAULT_OVERHEAD_PERCENT, app(TenantSettings::class)->overheadPercent($tenant));
    }

    public function test_active_workspace_is_used_when_no_tenant_is_given(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $tenant->update(['settings' => ['hourly_rate' => 60000, 'rounding_step' => 2500]]);

        $membership = $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail();
        app(TenantContext::class)->setMembership($membership);

        $settings = app(TenantSettings::class);

        $this->assertSame(60000, $settings->hourlyRate());
        $this->assertSame(2500, $settings->roundingStep());
        $this->assertSame($tenant->id, $settings->tenant()?->id);
    }

    public function test_other_workspaces_do_not_leak_their_settings(): void
    {
        [$userA, $tenantA] = $this->createWorkspace();
        [$userB, $tenantB] = $this->createWorkspace();
        $tenantA->update(['settings' => ['hourly_rate' => 60000]]);

        $membershipB = $userB->memberships()->where('tenant_id', $tenantB->id)->firstOrFail();
        app(TenantContext::class)->setMembership($membershipB);

        $this->assertSame(TenantSettings::DEFAULT_HOURLY_RATE, app(TenantSettings::class)->hourlyRate($tenantB));

        $membershipA = $userA->memberships()->where('tenant_id', $tenantA->id)->firstOrFail();
        app(TenantContext::class)->setMembership($membershipA);

        $this->assertSame(60000, app(TenantSettings::class)->hourlyRate());
        $this->assertInstanceOf(User::class, $userA);
    }
}
