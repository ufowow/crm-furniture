<?php

namespace Tests\Feature\Tariffs;

use App\Models\Order;
use App\Models\Role;
use App\Services\LimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The limits of the tariff (spec §10): the seats of the users in the
 * invitation, the orders per month at the creation, the own roles — 422 with
 * a Russian message naming the tariff and the settings.
 */
class LimitsTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    public function test_the_invitation_over_the_seats_of_the_tariff_is_422(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        // «Старт»: one seat, the owner occupies it already.
        $tenant->update(['plan' => 'starter']);

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->postJson('/tenant/invitations', ['email' => 'new@workshop.ru'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('max_users');

        $this->assertSame(1, $tenant->memberships()->count());
    }

    public function test_the_message_names_the_tariff_and_the_settings(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $tenant->update(['plan' => 'starter']);

        try {
            app(LimitService::class)->assertAllowed($tenant, LimitService::USERS);
            $this->fail('The limit must be violated.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertSame(
                'Тариф «Старт»: не больше 1 пользователя. Обновите тариф в настройках.',
                $error->errors()['max_users'][0],
            );
        }
    }

    public function test_the_seats_of_the_workshop_tariff(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $tenant->update(['plan' => 'workshop']);

        // Two seats are free: the owner and two more.
        $this->addMember($tenant);
        $this->addMember($tenant);

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->postJson('/tenant/invitations', ['email' => 'third@workshop.ru'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('max_users');
    }

    public function test_the_orders_over_the_monthly_limit_are_422(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $tenant->update(['plan' => 'starter']);

        [$product] = $this->createPricedProduct($tenant);

        // 20 orders of the current month — the limit of «Старт».
        for ($i = 0; $i < 20; $i++) {
            Order::query()->create([
                'tenant_id' => $tenant->id,
                'number' => Str::padLeft((string) ($i + 1), 6, '0'),
                'status_id' => $tenant->orderStatuses()->where('is_initial', true)->firstOrFail()->id,
                'created_by' => $owner->id,
                'custom_fields' => [],
            ]);
        }

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->postJson('/orders', [
                'client_id' => \App\Models\Client::factory()->create(['tenant_id' => $tenant->id])->id,
                'items' => [['product_id' => $product->id, 'qty' => 1]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('max_orders_per_month');
    }

    public function test_the_custom_role_of_the_lower_tariff_is_422(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $tenant->update(['plan' => 'starter']);
        $presetRoles = $tenant->roles()->count();

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->postJson('/roles', ['name' => 'Роль своя', 'permissions' => ['stock.view' => 'all']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('allow_custom_roles');

        $this->assertSame($presetRoles, $tenant->roles()->count());
    }

    public function test_the_ceh_tariff_allows_the_custom_roles(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $tenant->update(['plan' => 'ceh']);
        $presetRoles = $tenant->roles()->count();

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->postJson('/roles', ['name' => 'Роль своя', 'permissions' => ['stock.view' => 'all']])
            ->assertCreated();

        $this->assertSame($presetRoles + 1, $tenant->roles()->count());
    }

    public function test_the_orders_of_the_last_month_do_not_count(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $tenant->update(['plan' => 'starter']);

        // The order of the last month is out of the counter.
        $status = $tenant->orderStatuses()->where('is_initial', true)->firstOrFail();
        $order = Order::query()->create([
            'tenant_id' => $tenant->id,
            'number' => '900001',
            'status_id' => $status->id,
            'created_by' => $owner->id,
            'custom_fields' => [],
        ]);
        $order->created_at = now()->subMonth();
        $order->saveQuietly();

        $this->assertSame(0, app(LimitService::class)->usage($tenant, LimitService::ORDERS_PER_MONTH));
    }

    public function test_the_unknown_limit_is_not_a_restriction(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->assertTrue(app(LimitService::class)->check($tenant, 'unknown_key'));
    }

    /** The tariff is not the factory default in this test file. */
    public function test_the_new_workspace_starts_on_the_starter_tariff(): void
    {
        $this->assertSame('starter', config('tariffs.default'));
        $this->assertSame(1, config('tariffs.plans.starter.max_users'));
        $this->assertSame(20, config('tariffs.plans.starter.max_orders_per_month'));
        $this->assertFalse(config('tariffs.plans.starter.allow_custom_roles'));
        $this->assertNull(config('tariffs.plans.workshop.max_orders_per_month'));
        $this->assertTrue(config('tariffs.plans.ceh.allow_custom_roles'));
    }
}
