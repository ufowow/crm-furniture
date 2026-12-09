<?php

namespace Tests\Feature\Orders;

use App\Models\OrderStatus;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OrderStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Default statuses created with every workspace (spec §7, criterion 11.1).
 */
class OrderStatusesTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_creating_workspace_creates_four_default_statuses(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/tenants', ['name' => 'Мастерская', 'industry_preset' => 'metalworking']);

        $tenant = Tenant::query()->where('name', 'Мастерская')->firstOrFail();
        $statuses = $tenant->orderStatuses()->orderBy('position')->get();

        $this->assertSame(['Новый', 'В работе', 'Готов', 'Отгружен'], $statuses->pluck('name')->all());
        $this->assertSame(['new', 'in_progress', 'ready', 'shipped'], $statuses->pluck('key')->all());
        $this->assertSame([1, 2, 3, 4], $statuses->pluck('position')->all());

        $initial = $statuses->firstWhere('is_initial', true);
        $final = $statuses->firstWhere('is_final', true);

        $this->assertSame('new', $initial?->key);
        $this->assertSame([], $initial?->triggers);
        $this->assertSame('shipped', $final?->key);
    }

    public function test_writeoff_trigger_sits_on_in_progress_and_receipt_trigger_on_shipped(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $statuses = $tenant->orderStatuses()->get()->keyBy('key');

        $this->assertSame(
            [OrderStatus::TRIGGER_WRITEOFF_MATERIALS],
            $statuses->get('in_progress')?->triggers,
        );
        $this->assertSame(
            [OrderStatus::TRIGGER_ISSUE_RECEIPT],
            $statuses->get('shipped')?->triggers,
        );
        $this->assertSame([], $statuses->get('ready')?->triggers);
    }

    public function test_initial_status_is_the_start_of_new_orders(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $initial = app(OrderStatusService::class)->initial($tenant);

        $this->assertSame('new', $initial?->key);
        $this->assertSame('Новый', $initial?->name);
    }
}
