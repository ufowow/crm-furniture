<?php

namespace Tests\Feature\Settings;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The tariff block of the settings screen (spec §10): the three plans of
 * `config/tariffs.php`, the current consumption against the limits and the
 * manual switch (the payment — the open question 14.5).
 */
class TariffScreenTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    /** Orders of the current month for the «orders» counter of the block. */
    protected function createOrders($tenant, $owner, int $count): void
    {
        $status = $tenant->orderStatuses()->where('is_initial', true)->firstOrFail();

        for ($i = 1; $i <= $count; $i++) {
            Order::query()->create([
                'tenant_id' => $tenant->id,
                'number' => Str::padLeft((string) $i, 6, '0'),
                'status_id' => $status->id,
                'created_by' => $owner->id,
                'custom_fields' => [],
            ]);
        }
    }

    public function test_the_settings_screen_shows_the_plans_and_the_usage(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $tenant->update(['plan' => 'ceh']);

        $this->createOrders($tenant, $owner, 2);

        $this->actAsMember($owner, $tenant)->get('/settings')
            ->assertOk()
            ->assertSee('Тариф')
            // The three plans of the config with the price and the limits.
            ->assertSee('Старт')
            ->assertSee('Мастерская')
            ->assertSee('1990 ₽ в месяц')
            ->assertSee('990 ₽ в месяц')
            ->assertSee('бесплатно')
            ->assertSee('до 1 пользователя')
            ->assertSee('до 3 пользователей')
            ->assertSee('до 10 пользователей')
            ->assertSee('до 20 заказов в месяц')
            ->assertSee('без лимита заказов')
            ->assertSee('свои роли')
            // The consumption: one member and two orders of the month.
            ->assertSee('Пользователей: 1 из 10')
            ->assertSee('Заказов в этом месяце: 2 — без лимита')
            // The current plan is marked on the card.
            ->assertSee('value="ceh" checked', false)
            ->assertSee('Сменить тариф');
    }

    public function test_the_usage_shows_the_orders_limit_of_the_plan(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $tenant->update(['plan' => 'starter']);

        $this->createOrders($tenant, $owner, 5);

        $this->actAsMember($owner, $tenant)->get('/settings')
            ->assertOk()
            ->assertSee('Пользователей: 1 из 1')
            ->assertSee('Заказов в этом месяце: 5 из 20');
    }

    public function test_the_tariff_form_changes_the_plan(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->patch('/settings/tariff', ['plan' => 'workshop'])
            ->assertRedirect(route('settings.edit'))
            ->assertSessionHas('success', 'Тариф сохранён.');

        $this->assertSame('workshop', $tenant->refresh()->plan);

        $this->actAsMember($owner, $tenant)->get('/settings')
            ->assertOk()
            ->assertSee('value="workshop" checked', false);
    }

    public function test_the_tariff_update_rejects_an_unknown_plan(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->patchJson('/settings/tariff', ['plan' => 'pro'])
            ->assertStatus(422);

        $this->assertNotSame('pro', $tenant->refresh()->plan);
    }

    public function test_the_tariff_route_needs_the_settings_manage_right(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->memberWithRole($tenant, ['orders.view' => 'all']);

        $this->actAsMember($member, $tenant)
            ->patch('/settings/tariff', ['plan' => 'workshop'])
            ->assertForbidden();

        $this->assertNotSame('workshop', $tenant->refresh()->plan);
    }
}
