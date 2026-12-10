<?php

namespace Tests\Feature\Telegram;

use App\Jobs\SendTelegramNotification;
use App\Models\Material;
use App\Models\Notification;
use App\Services\NotificationPrefsService;
use App\Services\OrderService;
use App\Services\StockService;
use App\Services\TaskService;
use App\Services\Telegram\MessageRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\Support\FakeTelegramTransport;
use Tests\TestCase;

/**
 * The domain events (spec §15.2): what turns into a message and to whom —
 * the creation of the order, the shortage by the algorithm §15.3 (the soft
 * reserve), the shortage of the write-off, the assignment of the task, the
 * low stock of the warehouse and the flag `notify` of the statuses.
 *
 * The worker is launched by hand: the queued push is deferred to the commit
 * (`afterCommit`), and the test transaction never commits.
 */
class DomainEventsTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    protected FakeTelegramTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new FakeTelegramTransport;
        $this->app->instance(\App\Services\Telegram\TelegramTransport::class, $this->transport);
    }

    /** The worker of every pending message (the dispatcher + the queue). */
    private function work(): void
    {
        Notification::query()->where('status', Notification::STATUS_PENDING)->get()
            ->each(fn (Notification $notification) => $this->workOne($notification->id));
    }

    private function workOne(int $id): void
    {
        (new SendTelegramNotification($id))->handle(
            $this->transport,
            app(MessageRenderer::class),
            app(NotificationPrefsService::class),
        );
    }

    /** The last message delivered to the chat of the owner. */
    private function lastText(string $chatId = '100'): string
    {
        $texts = $this->transport->to($chatId);

        return $texts === [] ? '' : $texts[count($texts) - 1];
    }

    /** The order of one position of the product «2 м of the pipe» (the product is created once). */
    private function orderOfOneProduct($owner, $tenant, array $extra = [], ?int $productId = null): \App\Models\Order
    {
        $productId ??= $this->createPricedProduct($tenant, stockQty: 1)[0]->id;

        return $this->createOrder($owner, $tenant, [['product_id' => $productId, 'qty' => 1]], $extra);
    }

    public function test_order_created_notifies_the_managers(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);
        [$product] = $this->createPricedProduct($tenant);

        $manager = $this->memberWithRole($tenant, ['orders.view' => 'all']);
        $manager->update(['telegram_chat_id' => '200']);

        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->assertSame(2, Notification::query()->where('event_code', 'order.created')->count());

        $this->work();

        $text = $this->lastText();
        $this->assertStringContainsString($order->number, $text);
        $this->assertStringContainsString('Открыть: ', $text);
    }

    public function test_shortage_for_order_follows_the_soft_reserve_algorithm(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        // One material with the stock of 1 м for all the orders.
        $productId = $this->createPricedProduct($tenant, stockQty: 1)[0]->id;

        // The order needs 2 м: the first one misses 1 м.
        $first = $this->orderOfOneProduct($owner, $tenant, ['due_date' => '2026-12-15'], $productId);
        $this->work();
        $this->assertStringContainsString('Под Заказ №'.$first->number.' не хватает 1 м', $this->lastText());

        // The second order with a LATER term: the need of the first is
        // reserved (§15.3) — available is 0, the missing is the whole 2 м.
        $this->orderOfOneProduct($owner, $tenant, ['due_date' => '2026-12-20'], $productId);
        $this->work();
        $this->assertStringContainsString('не хватает 2 м', $this->lastText());

        // The order without a term reserves nothing: the shortage is again 1.
        $this->orderOfOneProduct($owner, $tenant, [], $productId);
        $this->work();
        $this->assertStringContainsString('не хватает 1 м', $this->lastText());

        // One message per order and material per day (the dedup key).
        $this->assertSame(3, Notification::query()->where('event_code', 'stock.shortage_for_order')->count());
    }

    public function test_writeoff_shortage_is_notified(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        // Only 1 м on the stock: the write-off of «В работе» misses 1 м.
        $order = $this->orderOfOneProduct($owner, $tenant);
        $this->writeoffOrder($owner, $tenant, $order);

        $notification = Notification::query()->where('event_code', 'stock.writeoff_shortage')->sole();

        $this->assertSame($owner->id, $notification->user_id);

        $this->workOne($notification->id);

        $this->assertStringContainsString('Труба 40×40: не хватило 1 м', $this->lastText());
    }

    public function test_status_change_notifies_the_audience_and_the_assignee(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        // The assignee with the 'own' scope of orders.view: the personal
        // recipient is allowed with any scope (§15.2).
        $assignee = $this->memberWithRole($tenant, ['orders.view' => 'own']);
        $assignee->update(['telegram_chat_id' => '300']);

        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        app(OrderService::class)->update($order, ['assignee_id' => $assignee->id], $owner);

        $this->writeoffOrder($owner, $tenant, $order);

        // The audience with the 'all' scope (the owner) + the assignee.
        $statusNotifications = Notification::query()
            ->where('event_code', 'order.status_changed')
            ->orderBy('user_id')
            ->get();

        $this->assertSame([$owner->id, $assignee->id], $statusNotifications->pluck('user_id')->all());

        $this->workOne($statusNotifications->first()->id);

        $this->assertStringContainsString('Статус: Новый → В работе', $this->lastText());
    }

    /** Only the assignee gets the status of HIS order — the 'own' scope is not the audience. */
    public function test_status_change_is_silent_for_the_other_own_scope_members(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $assignee = $this->memberWithRole($tenant, ['orders.view' => 'own']);
        $assignee->update(['telegram_chat_id' => '300']);
        $observer = $this->memberWithRole($tenant, ['orders.view' => 'own']);
        $observer->update(['telegram_chat_id' => '400']);

        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        app(OrderService::class)->update($order, ['assignee_id' => $assignee->id], $owner);

        $this->writeoffOrder($owner, $tenant, $order);

        $recipients = Notification::query()->where('event_code', 'order.status_changed')->pluck('user_id');

        $this->assertSame([$owner->id, $assignee->id], $recipients->all());
    }

    public function test_status_with_notify_off_is_silent(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $inProgress = $tenant->orderStatuses()->where('key', 'in_progress')->firstOrFail();
        $inProgress->update(['notify' => false]);

        $this->writeoffOrder($owner, $tenant, $order);

        $this->assertSame(0, Notification::query()->where('event_code', 'order.status_changed')->count());
    }

    public function test_final_status_triggers_the_client_notify_stub(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $final = $tenant->orderStatuses()->where('is_final', true)->firstOrFail();

        Log::spy();
        Log::shouldReceive('info')->with('client-notify-stub', \Mockery::on(
            fn (array $context) => $context['order'] === $order->number && $context['status'] === $final->name,
        ));

        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/status", ['status_id' => $final->id])
            ->assertOk();
    }

    public function test_task_assigned_notifies_the_assignee(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $assignee = $this->memberWithRole($tenant, ['tasks.view' => 'own']);
        $assignee->update(['telegram_chat_id' => '300']);

        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $tasks = app(TaskService::class);
        $task = $tasks->create($order, 'Позвонить клиенту', null, $owner);
        $tasks->assign($task, $assignee, $owner);

        $notification = Notification::query()->where('event_code', 'task.assigned')->sole();

        $this->assertSame($assignee->id, $notification->user_id);

        $this->workOne($notification->id);

        $this->assertStringContainsString('Позвонить клиенту', $this->lastText('300'));
    }

    public function test_task_reassignment_to_the_same_person_is_silent(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $assignee = $this->memberWithRole($tenant, ['tasks.view' => 'own']);
        $assignee->update(['telegram_chat_id' => '300']);

        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $tasks = app(TaskService::class);
        $task = $tasks->create($order, 'Позвонить клиенту', $assignee, $owner);
        $tasks->assign($task, $assignee, $owner);

        $this->assertSame(0, Notification::query()->where('event_code', 'task.assigned')->count());
    }

    public function test_stock_low_waits_for_the_digest_of_the_morning(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        // The fixed moment: 15:00 in Moscow — the morning is tomorrow.
        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00', 'UTC'));

        $material = Material::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Фанера',
            'unit' => 'лист',
            'stock_qty' => 12,
            'min_stock_qty' => 10,
        ]);

        // The movements need the workspace of the tenant context (the
        // BelongsToTenant trait fills the tenant of the movement).
        $this->setTenantContext($owner, $tenant);

        app(StockService::class)->writeoff($material, 5);

        $notification = Notification::query()->where('event_code', 'stock.low')->sole();

        // The default mode of the event is the digest (§15.2): the next
        // local 09:00, Europe/Moscow = 06:00 UTC.
        $this->assertSame('2026-12-12 06:00:00', $notification->scheduled_at->format('Y-m-d H:i:s'));

        $this->workOne($notification->id);

        $this->assertStringContainsString('Фанера — осталось 7 лист (минимум 10)', $this->lastText());

        Carbon::setTestNow();
    }
}
