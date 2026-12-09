<?php

namespace Tests\Feature\Orders;

use App\Models\Client;
use App\Models\Order;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * HTML screens of orders and tasks (spec §8.1): indicators on top of the list,
 * the creation form, the card with the status change and the shortage warnings.
 * The money of an order is on the screen only with the 'all' scope of
 * orders.view — executors see their orders without any money (criterion 11.5).
 */
class OrderScreensTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    public function test_orders_screen_shows_indicators_list_and_money_for_owner(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], [
            'prepayment' => 100000,
        ]);

        $this->actAsMember($owner, $tenant)
            ->get('/orders')
            ->assertOk()
            ->assertSee('Заказы')
            ->assertSee('В работе')
            ->assertSee('К отгрузке')
            ->assertSee('К получению')
            ->assertSee('Просроченные')
            ->assertSee($order->number)
            ->assertSee('5 750,00') // total of the order, kopecks → rubles
            ->assertSee('4 750,00') // balance due
            ->assertSee('Новый заказ')
            ->assertSee(route('orders.show', $order->id))
            ->assertSee(route('tasks.index'));
    }

    public function test_overdue_order_is_counted_and_filtered(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], [
            'due_date' => now()->subDay()->toDateString(),
        ]);

        $this->actAsMember($owner, $tenant)
            ->get('/orders')
            ->assertOk()
            ->assertSee('Просрочен');

        $this->actAsMember($owner, $tenant)
            ->get('/orders?due=overdue')
            ->assertOk()
            ->assertSee('Просроченные')
            ->assertSee('Просрочен');

        $ready = $tenant->orderStatuses()->where('key', 'ready')->firstOrFail();
        $order = Order::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->actAsMember($owner, $tenant)
            ->post("/orders/{$order->id}/status", ['status_id' => $ready->id])
            ->assertRedirect(route('orders.show', $order));

        $this->actAsMember($owner, $tenant)
            ->get('/orders?status=ready')
            ->assertOk()
            ->assertSee('Готов');
    }

    public function test_order_is_created_from_html_form(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $client = Client::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Иван Петров']);

        $this->actAsMember($owner, $tenant)
            ->post('/orders', [
                'client_id' => $client->id,
                'items' => [['product_id' => $product->id, 'qty' => '2']],
                'prepayment' => 150000, // rubles → kopecks in the form
                'due_date' => now()->addWeek()->toDateString(),
                'note' => 'Срочно',
            ])
            ->assertRedirect('/orders')
            ->assertSessionHas('success');

        $order = Order::query()->where('tenant_id', $tenant->id)->sole();
        $this->assertSame('000001', $order->number);
        $this->assertSame(150000, $order->prepayment);
        $this->assertSame('Срочно', $order->note);
        $this->assertSame(2.0, (float) $order->items()->first()->qty);

        $this->actAsMember($owner, $tenant)
            ->get('/orders')
            ->assertOk()
            ->assertSee('Иван Петров')
            ->assertSee('000001');
    }

    public function test_executor_sees_the_list_without_money(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], [
            'assignee_id' => $executor->id,
            'prepayment' => 100000,
        ]);

        $this->actAsMember($executor, $tenant)
            ->get('/orders')
            ->assertOk()
            ->assertSee('В работе')
            ->assertDontSee('5 750,00')
            ->assertDontSee('4 750,00')
            ->assertDontSee('К получению')
            ->assertDontSee('Новый заказ')
            ->assertDontSee('name="prepayment"', false)
            ->assertDontSee('name="items[][product_id]"', false);
    }

    public function test_order_card_shows_positions_totals_and_status_change(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant, stockQty: 5);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 2]], [
            'prepayment' => 100000,
            'note' => 'Позвонить клиенту',
        ]);
        $inProgress = $tenant->orderStatuses()->where('key', 'in_progress')->firstOrFail();

        $this->actAsMember($owner, $tenant)
            ->get("/orders/{$order->id}")
            ->assertOk()
            ->assertSee($order->number)
            ->assertSee('Стол')
            ->assertSee('Позвонить клиенту')
            ->assertSee('11 500,00') // total of two positions
            ->assertSee('Изменить предоплату')
            ->assertSee('name="status_id"', false)
            ->assertSee('Удалить заказ');

        $this->actAsMember($owner, $tenant)
            ->post("/orders/{$order->id}/status", ['status_id' => $inProgress->id])
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHas('success');

        $this->assertSame('in_progress', $order->fresh()->status->key);

        // The prepayment is editable from the card (orders.edit).
        $this->actAsMember($owner, $tenant)
            ->patch("/orders/{$order->id}", ['prepayment' => 500000])
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHas('success');

        $this->assertSame(500000, $order->fresh()->prepayment);
    }

    public function test_shortage_warnings_are_shown_on_the_card(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant, stockQty: 0.5);
        // 1.5 units × 2 m of the material = 3 m required, 2.5 m short of the 0.5 m stock.
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1.5]]);
        $inProgress = $tenant->orderStatuses()->where('key', 'in_progress')->firstOrFail();

        $this->actAsMember($owner, $tenant)
            ->post("/orders/{$order->id}/status", ['status_id' => $inProgress->id])
            ->assertRedirect(route('orders.show', $order));

        $this->actAsMember($owner, $tenant)
            ->get("/orders/{$order->id}")
            ->assertOk()
            ->assertSee('Не хватило материалов')
            ->assertSee('не хватило 2.5 м');
    }

    public function test_executor_sees_their_card_without_money_and_buttons(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], [
            'assignee_id' => $executor->id,
            'prepayment' => 100000,
        ]);

        $this->actAsMember($executor, $tenant)
            ->get("/orders/{$order->id}")
            ->assertOk()
            ->assertSee($order->number)
            ->assertSee('Стол')
            ->assertDontSee('5 750,00')
            ->assertDontSee('Итого')
            ->assertDontSee('Маржа')
            ->assertDontSee('Изменить предоплату')
            ->assertDontSee('Удалить заказ');
    }

    public function test_order_card_tasks_take_and_complete(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], [
            'assignee_id' => $executor->id,
        ]);

        $this->actAsMember($owner, $tenant)
            ->post('/tasks', ['order_id' => $order->id, 'title' => 'Покраска каркаса'])
            ->assertRedirect(route('tasks.index'))
            ->assertSessionHas('success');

        $task = Task::query()->sole();

        $this->actAsMember($owner, $tenant)
            ->get("/orders/{$order->id}")
            ->assertOk()
            ->assertSee('Покраска каркаса')
            ->assertSee('свободно')
            ->assertSee(route('tasks.take', $task->id));

        $this->actAsMember($executor, $tenant)
            ->get("/orders/{$order->id}")
            ->assertOk()
            ->assertSee(route('tasks.take', $task->id))
            ->assertDontSee('Новое задание');

        // Take from the HTML button, then complete.
        $this->actAsMember($executor, $tenant)
            ->post("/tasks/{$task->id}/take")
            ->assertRedirect(route('tasks.index'))
            ->assertSessionHas('success');

        $this->actAsMember($executor, $tenant)
            ->get("/orders/{$order->id}")
            ->assertOk()
            ->assertSee(route('tasks.complete', $task->id));

        $this->actAsMember($executor, $tenant)
            ->post("/tasks/{$task->id}/complete")
            ->assertRedirect(route('tasks.index'))
            ->assertSessionHas('success');

        $this->assertSame('done', $task->fresh()->status);
    }

    public function test_tasks_screen_renders_for_owner_and_executor(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], [
            'assignee_id' => $executor->id,
        ]);
        $task = $this->actAsMember($owner, $tenant)
            ->postJson('/tasks', ['order_id' => $order->id, 'title' => 'Проверить швы', 'assignee_id' => $executor->id])
            ->assertCreated()
            ->json('data.id');

        $this->actAsMember($owner, $tenant)
            ->get('/tasks')
            ->assertOk()
            ->assertSee('Задания мастерской')
            ->assertSee('Проверить швы')
            ->assertSee(route('orders.show', $order->id));

        // The executor takes the task into work, both see the complete button.
        $this->actAsMember($executor, $tenant)->post("/tasks/{$task}/take")->assertRedirect(route('tasks.index'));

        $this->actAsMember($owner, $tenant)
            ->get('/tasks')
            ->assertOk()
            ->assertSee('В работе')
            ->assertSee(route('tasks.complete', $task));

        $this->actAsMember($executor, $tenant)
            ->get('/tasks')
            ->assertOk()
            ->assertSee('Проверить швы')
            ->assertSee('В работе')
            ->assertSee(route('tasks.complete', $task));
    }

    public function test_navigation_links_to_orders_and_tasks(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);

        $this->actAsMember($owner, $tenant)
            ->get('/orders')
            ->assertOk()
            ->assertSee(route('orders.index'), false)
            ->assertSee(route('tasks.index'), false);
    }
}
