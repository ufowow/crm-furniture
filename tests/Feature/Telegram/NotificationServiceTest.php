<?php

namespace Tests\Feature\Telegram;

use App\Jobs\SendTelegramNotification;
use App\Models\Notification;
use App\Models\NotificationPref;
use App\Services\NotificationPrefsService;
use App\Services\NotificationService;
use App\Services\Telegram\MessageRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesWorkspace;
use Tests\Support\FakeTelegramTransport;
use Tests\TestCase;

/**
 * The core of the notifications (spec §15.7): the recipients by the rights,
 * the financial filter (§15.1.4), the idempotency by the dedup key, the
 * subscription modes and the quiet hours (§15.4), the second check of the
 * rights at the sending (§15.1.3).
 *
 * The worker is launched by hand: the queued push is deferred to the commit
 * (`afterCommit`), and the test transaction never commits — the queue of
 * the request is checked by `Bus::fake`, the delivery by the job `handle`.
 */
class NotificationServiceTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    protected FakeTelegramTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new FakeTelegramTransport;
        $this->app->instance(\App\Services\Telegram\TelegramTransport::class, $this->transport);
    }

    private function service(): NotificationService
    {
        return app(NotificationService::class);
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

    public function test_recipients_need_right_chat_and_subscription(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        // With the right and the chat — gets it.
        $manager = $this->memberWithRole($tenant, ['orders.view' => 'all']);
        $manager->update(['telegram_chat_id' => '200']);

        // With the right but without the chat — does not.
        $this->memberWithRole($tenant, ['orders.view' => 'all']);

        // With the chat but without the right of this event — does not.
        $stranger = $this->memberWithRole($tenant, ['tasks.view' => 'own']);
        $stranger->update(['telegram_chat_id' => '300']);

        $created = $this->service()->notify($tenant, 'order.created', ['number' => '000001']);

        $this->assertSame(2, $created);
        $this->assertSame(2, Notification::query()->count());
    }

    public function test_financial_event_goes_only_to_finance_members(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $bookkeeper = $this->memberWithRole($tenant, ['finance.view_profit' => 'all']);
        $bookkeeper->update(['telegram_chat_id' => '200']);

        $storekeeper = $this->memberWithRole($tenant, ['orders.view' => 'all']);
        $storekeeper->update(['telegram_chat_id' => '300']);

        // The owner and the bookkeeper: both have the financial right.
        $this->assertSame(2, $this->service()->notify($tenant, 'order.margin_low', ['number' => '000001']));

        // The margin event for the audience with orders.view: the
        // storekeeper has the right of the event but no financial one, the
        // bookkeeper — vice versa; the owner gets it alone.
        $this->assertSame(1, $this->service()->notify($tenant, 'order.created', ['number' => '000001'], financial: true));
    }

    public function test_dedup_key_suppresses_the_second_message(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $this->assertSame(1, $this->service()->notify($tenant, 'stock.low', ['name' => 'Труба'], dedupKey: 'stock.low:1:2026-12-11'));
        $this->assertSame(0, $this->service()->notify($tenant, 'stock.low', ['name' => 'Труба'], dedupKey: 'stock.low:1:2026-12-11'));

        // Another day — the new message.
        $this->assertSame(1, $this->service()->notify($tenant, 'stock.low', ['name' => 'Труба'], dedupKey: 'stock.low:1:2026-12-12'));

        // The failed row does not suppress: the message goes again (§15.7).
        Notification::query()->where('dedup_key', 'like', 'stock.low:1:2026-12-12%')->update(['status' => Notification::STATUS_FAILED]);
        $this->assertSame(1, $this->service()->notify($tenant, 'stock.low', ['name' => 'Труба'], dedupKey: 'stock.low:1:2026-12-12'));
        $this->assertSame(1, Notification::query()->where('dedup_key', 'like', 'stock.low:1:2026-12-12%')->count());
    }

    public function test_pref_off_silences_the_event(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        app(NotificationPrefsService::class)
            ->set($owner, $tenant, 'order.created', NotificationPref::MODE_OFF);

        $this->assertSame(0, $this->service()->notify($tenant, 'order.created', ['number' => '1']));
        $this->assertSame(0, $this->transport->count());
    }

    public function test_pref_digest_moves_the_message_to_the_morning(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        Carbon::setTestNow(Carbon::parse('2026-12-11 15:00:00', 'UTC'));

        app(NotificationPrefsService::class)
            ->set($owner, $tenant, 'stock.low', NotificationPref::MODE_DIGEST);

        Bus::fake();

        $this->service()->notify($tenant, 'stock.low', ['name' => 'Труба']);

        // The next local 09:00 (Europe/Moscow = 06:00 UTC) is tomorrow.
        $this->assertSame('2026-12-12 06:00:00', Notification::query()->sole()->scheduled_at->format('Y-m-d H:i:s'));
        Bus::assertNotDispatched(SendTelegramNotification::class);

        Carbon::setTestNow();
    }

    public function test_quiet_hours_move_the_instant_message_to_the_morning(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        // 23:00 in Moscow = 20:00 UTC.
        Carbon::setTestNow(Carbon::parse('2026-12-11 20:00:00', 'UTC'));
        Bus::fake();

        $this->service()->notify($tenant, 'order.created', ['number' => '1']);

        $this->assertSame('2026-12-12 05:00:00', Notification::query()->sole()->scheduled_at->format('Y-m-d H:i:s'));
        Bus::assertNotDispatched(SendTelegramNotification::class);

        Carbon::setTestNow();
    }

    public function test_instant_event_goes_to_the_queue_not_in_the_request(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        // The working hours of the workspace: no quiet hours.
        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00', 'UTC'));
        Bus::fake();

        $this->service()->notify($tenant, 'order.created', ['number' => '1']);

        Bus::assertDispatched(SendTelegramNotification::class);
        $this->assertSame(0, $this->transport->count());

        Carbon::setTestNow();
    }

    public function test_double_check_skips_when_the_right_is_gone(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00', 'UTC'));

        $manager = $this->memberWithRole($tenant, ['orders.view' => 'all']);
        $manager->update(['telegram_chat_id' => '200']);

        // The queue holds the message: in the request it is only created.
        Queue::fake();
        $this->service()->notify($tenant, 'order.created', ['number' => '1']);

        // The right is taken away after the creation (§15.1.3) — the worker
        // checks it once more at the moment of the sending.
        $manager->memberships()->first()->role->rolePermissions()->delete();

        $this->workOne(Notification::query()->where('user_id', $manager->id)->sole()->id);

        $sent = Notification::query()->where('user_id', $manager->id)->sole();
        $this->assertSame(Notification::STATUS_SKIPPED, $sent->status);
        $this->assertSame(0, $this->transport->count());

        Carbon::setTestNow();
    }

    public function test_job_marks_the_sent_status_with_the_time(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00', 'UTC'));

        $this->service()->notify($tenant, 'order.created', ['number' => '000009', 'client' => 'Иванов']);
        $this->work();

        $notification = Notification::query()->sole();

        $this->assertSame(Notification::STATUS_SENT, $notification->status);
        $this->assertSame(1, $notification->attempts);
        $this->assertNotNull($notification->sent_at);
        $this->assertSame(1, $this->transport->count());

        Carbon::setTestNow();
    }

    public function test_unknown_event_is_ignored(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $this->assertSame(0, $this->service()->notify($tenant, 'task.changed', []));
    }

    public function test_message_uses_the_terminology_of_the_workspace(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $tenant->update(['settings' => ['terminology' => ['order' => 'Заказ-наряд']]]);

        $this->service()->notify($tenant, 'order.created', ['number' => '000042', 'client' => 'Иванов']);
        $this->work();

        $this->assertStringContainsString('Заказ-наряд №000042', $this->transport->to('100')[0]);
    }

    public function test_user_data_is_escaped_in_the_html(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $this->service()->notify($tenant, 'stock.low', [
            'name' => 'Труба <b>20×20</b>',
            'qty' => '2', 'min' => '5', 'unit' => 'м',
        ]);
        $this->work();

        $text = $this->transport->to('100')[0];

        $this->assertStringContainsString('&lt;b&gt;20×20&lt;/b&gt;', $text);
        $this->assertStringNotContainsString('<b>20×20', $text);
    }

    public function test_time_zone_of_the_workspace_sets_the_schedule(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);
        $tenant->update(['settings' => ['timezone' => 'Asia/Yekaterinburg']]);

        // 21:30 of Yekaterinburg = 16:30 UTC — the quiet hours.
        Carbon::setTestNow(Carbon::parse('2026-12-11 16:30:00', 'UTC'));

        $this->service()->notify($tenant, 'order.created', ['number' => '1']);

        // 08:00 of the next morning in Yekaterinburg = 03:00 UTC.
        $this->assertSame('2026-12-12 03:00:00', Notification::query()->sole()->scheduled_at->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }
}
