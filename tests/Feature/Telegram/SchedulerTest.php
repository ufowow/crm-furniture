<?php

namespace Tests\Feature\Telegram;

use App\Models\Notification;
use App\Services\NotificationPrefsService;
use App\Services\Telegram\MessageRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\Support\FakeTelegramTransport;
use Tests\TestCase;

/**
 * The scheduler (spec §15.7.4): at the local 09:00 of the workspace — the
 * overdue orders and the morning digest (the money only to the financial
 * ones, §15.1.4), at the other hours — nothing; the second run of the same
 * morning does not duplicate (the dedup keys with the date).
 */
class SchedulerTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    protected FakeTelegramTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new FakeTelegramTransport;
        $this->app->instance(\App\Services\Telegram\TelegramTransport::class, $this->transport);
    }

    private function work(): void
    {
        Notification::query()->where('status', Notification::STATUS_PENDING)->get()
            ->each(fn (Notification $notification) => $this->workOne($notification->id));
    }

    private function workOne(int $id): void
    {
        (new \App\Jobs\SendTelegramNotification($id))->handle(
            $this->transport,
            app(MessageRenderer::class),
            app(NotificationPrefsService::class),
        );
    }

    /** The last message delivered to the chat. */
    private function lastText(string $chatId = '100'): string
    {
        $texts = $this->transport->to($chatId);

        return $texts === [] ? '' : $texts[count($texts) - 1];
    }

    public function test_the_morning_creates_the_overdue_and_the_digest(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);
        $this->setTenantContext($owner, $tenant);

        // Yesterday morning: both orders are created «yesterday».
        Carbon::setTestNow(Carbon::parse('2026-12-10 06:02:00', 'UTC'));

        [$product] = $this->createPricedProduct($tenant);
        $overdue = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], [
            'due_date' => '2026-12-10',
        ]);
        $dueToday = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], [
            'due_date' => '2026-12-11',
        ]);

        // 09:00 of Moscow the next day = 06:00 UTC (within the window of 5 minutes).
        Carbon::setTestNow(Carbon::parse('2026-12-11 06:02:00', 'UTC'));

        $this->artisan('notifications:dispatch')->assertSuccessful();
        $this->work();

        // The overdue order — a personal message.
        $overdueNotification = Notification::query()
            ->where('event_code', 'order.overdue')
            ->where('user_id', $owner->id)
            ->sole();

        // `work()` has delivered everything already: the overdue text is
        // among the answers.
        $this->assertTrue(collect($this->transport->to('100'))
            ->contains(fn (string $text) => str_contains($text, $overdue->number.' — просрочен')));

        // The digest — one message per recipient. The owner has all the
        // rights (§6.2), so he is a financial recipient too.
        $digest = Notification::query()->where('event_code', 'digest.daily')->where('user_id', $owner->id)->sole();
        $this->assertTrue($digest->isFinancial());

        $this->workOne($digest->id);

        $digestText = $this->lastText();

        $this->assertStringContainsString('Утро 11.12', $digestText);
        $this->assertStringContainsString('Создано за вчера: 2', $digestText);
        $this->assertStringContainsString('Отгружено за вчера: 0', $digestText);
        $this->assertStringContainsString('№'.$dueToday->number, $digestText);

        Carbon::setTestNow();
    }

    public function test_the_financial_member_gets_the_money_of_the_digest(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $this->setTenantContext($owner, $tenant);

        // The bookkeeper with the right of the reports of the finance.
        $bookkeeper = $this->memberWithRole($tenant, ['finance.reports' => 'all', 'finance.view_profit' => 'all']);
        $bookkeeper->update(['telegram_chat_id' => '200']);

        Carbon::setTestNow(Carbon::parse('2026-12-11 06:02:00', 'UTC'));

        $this->artisan('notifications:dispatch')->assertSuccessful();
        $this->work();

        $digest = Notification::query()->where('event_code', 'digest.daily')->where('user_id', $bookkeeper->id)->sole();

        $this->assertTrue($digest->isFinancial());

        $this->workOne($digest->id);

        $text = $this->transport->to('200')[0];

        $this->assertStringContainsString('Выручка за вчера: 0 ₽', $text);
        $this->assertStringContainsString('Прибыль за вчера: 0 ₽', $text);

        Carbon::setTestNow();
    }

    public function test_the_other_hours_are_quiet(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);
        $this->setTenantContext($owner, $tenant);

        // 15:00 of Moscow = 12:00 UTC — not the morning.
        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00', 'UTC'));

        $this->artisan('notifications:dispatch')->assertSuccessful();

        $this->assertSame(0, Notification::query()->where('event_code', 'digest.daily')->count());
        $this->assertSame(0, Notification::query()->where('event_code', 'order.overdue')->count());

        Carbon::setTestNow();
    }

    public function test_the_second_run_of_the_same_morning_is_quiet(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);
        $this->setTenantContext($owner, $tenant);

        Carbon::setTestNow(Carbon::parse('2026-12-11 06:01:00', 'UTC'));

        $this->artisan('notifications:dispatch')->assertSuccessful();

        $first = Notification::query()->count();

        // The next minute of the same morning.
        Carbon::setTestNow(Carbon::parse('2026-12-11 06:03:00', 'UTC'));

        $this->artisan('notifications:dispatch')->assertSuccessful();

        $this->assertSame($first, Notification::query()->count());

        // The next morning — the new messages.
        Carbon::setTestNow(Carbon::parse('2026-12-12 06:01:00', 'UTC'));

        $this->artisan('notifications:dispatch')->assertSuccessful();

        $this->assertGreaterThan($first, Notification::query()->count());

        Carbon::setTestNow();
    }

    public function test_the_morning_is_defined_by_the_time_zone_of_the_workspace(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);
        $this->setTenantContext($owner, $tenant);

        // Yekaterinburg: 09:00 of the local morning = 04:00 UTC.
        $tenant->update(['settings' => ['timezone' => 'Asia/Yekaterinburg']]);

        Carbon::setTestNow(Carbon::parse('2026-12-11 04:01:00', 'UTC'));

        $this->artisan('notifications:dispatch')->assertSuccessful();

        $this->assertGreaterThan(0, Notification::query()->where('event_code', 'digest.daily')->count());

        Carbon::setTestNow();
    }
}
