<?php

namespace Tests\Feature\Telegram;

use App\Models\Material;
use App\Models\Order;
use App\Services\Telegram\TelegramTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\Support\FakeTelegramTransport;
use Tests\TestCase;

/**
 * The webhook of the bot (spec §15.5, §15.6): the secret of the header, the
 * answer always 200, the commands /start (the link token), /stop, /help,
 * /today and /stock with the rights of the member.
 */
class WebhookTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    protected FakeTelegramTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new FakeTelegramTransport;
        $this->app->instance(TelegramTransport::class, $this->transport);

        Config::set('services.telegram.secret', 'test-secret');
        Config::set('services.telegram.bot_username', 'ceh_uchet_bot');
    }

    /** POST of one Telegram update. */
    private function webhook(array $message): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/telegram/webhook', ['update_id' => 1, 'message' => $message]);
    }

    private function message(string $text, string $chatId = '777'): array
    {
        return ['message_id' => 1, 'chat' => ['id' => (int) $chatId], 'text' => $text];
    }

    /** The last answer to the chat (the events before it also write there). */
    private function lastAnswer(string $chatId = '777'): string
    {
        $texts = $this->transport->to($chatId);

        return $texts === [] ? '' : $texts[count($texts) - 1];
    }

    public function test_the_webhook_requires_the_secret_header(): void
    {
        // Without the header at all — 403 (§15.5).
        $this->webhook($this->message('/help'))->assertForbidden();
        $this->assertSame(0, $this->transport->count());
    }

    public function test_the_wrong_secret_is_forbidden(): void
    {
        $this->postJson('/telegram/webhook', ['message' => $this->message('/help')], [
            'X-Telegram-Bot-Api-Secret-Token' => 'wrong',
        ])->assertForbidden();

        $this->assertSame(0, $this->transport->count());
    }

    public function test_the_correct_secret_gets_the_answer_200_even_on_an_error(): void
    {
        $this->postJson('/telegram/webhook', ['message' => $this->message('/help')], [
            'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
        ])->assertOk();

        $this->assertSame(1, $this->transport->count());
    }

    public function test_start_with_a_token_links_the_chat(): void
    {
        [$owner] = $this->createWorkspace();

        $service = app(\App\Services\Telegram\TelegramLinkService::class);
        $token = $service->issueToken($owner);

        $this->postJson('/telegram/webhook', ['message' => $this->message('/start '.$token)], [
            'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
        ])->assertOk();

        $this->assertSame('777', $owner->refresh()->telegram_chat_id);
        $this->assertStringContainsString('Telegram подключён', $this->transport->to('777')[0]);
    }

    public function test_start_without_a_token_answers_the_help(): void
    {
        $this->postJson('/telegram/webhook', ['message' => $this->message('/start')], [
            'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
        ])->assertOk();

        $this->assertStringContainsString('/today', $this->transport->to('777')[0]);
    }

    public function test_stop_unlinks_the_user(): void
    {
        [$owner] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '777']);

        $this->postJson('/telegram/webhook', ['message' => $this->message('/stop')], [
            'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
        ])->assertOk();

        $this->assertNull($owner->refresh()->telegram_chat_id);
        $this->assertStringContainsString('отвязан', $this->transport->to('777')[0]);
    }

    public function test_unknown_text_answers_the_help(): void
    {
        $this->postJson('/telegram/webhook', ['message' => $this->message('привет')], [
            'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
        ])->assertOk();

        $this->assertStringContainsString('Команды:', $this->transport->to('777')[0]);
    }

    public function test_today_lists_the_orders_due_today_and_the_tasks(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '777']);
        $this->setTenantContext($owner, $tenant);

        // The morning of the workspace — «today» is a fixed date.
        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00', 'UTC'));

        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], [
            'due_date' => '2026-12-11',
        ]);
        app(\App\Services\OrderService::class)->update($order, ['assignee_id' => $owner->id], $owner);

        app(\App\Services\TaskService::class)->create($order, 'Позвонить Иванову', $owner, $owner);

        $this->postJson('/telegram/webhook', ['message' => $this->message('/today')], [
            'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
        ])->assertOk();

        $text = $this->lastAnswer();

        $this->assertStringContainsString('Срок сегодня', $text);
        $this->assertStringContainsString('№'.$order->number, $text);
        $this->assertStringContainsString('Позвонить Иванову', $text);

        Carbon::setTestNow();
    }

    public function test_today_respects_the_own_scope(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $this->setTenantContext($owner, $tenant);

        // The member sees only HIS orders (§15.1.2: the rights by the role).
        $member = $this->memberWithRole($tenant, ['orders.view' => 'own']);
        $member->update(['telegram_chat_id' => '777']);

        [$product] = $this->createPricedProduct($tenant);
        $foreign = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], [
            'due_date' => '2026-12-11',
        ]);
        $his = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], [
            'due_date' => '2026-12-11',
            'assignee_id' => $member->id,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00', 'UTC'));

        $this->postJson('/telegram/webhook', ['message' => $this->message('/today')], [
            'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
        ])->assertOk();

        $text = $this->lastAnswer();

        $this->assertStringContainsString('№'.$his->number, $text);
        $this->assertStringNotContainsString('№'.$foreign->number, $text);

        Carbon::setTestNow();
    }

    public function test_stock_needs_the_stock_view_right(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $this->setTenantContext($owner, $tenant);

        $worker = $this->memberWithRole($tenant, ['orders.view' => 'own']);
        $worker->update(['telegram_chat_id' => '777']);

        $this->postJson('/telegram/webhook', ['message' => $this->message('/stock')], [
            'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
        ])->assertOk();

        $this->assertStringContainsString('Нет доступа', $this->transport->to('777')[0]);
    }

    public function test_stock_lists_the_materials_below_the_minimum(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $this->setTenantContext($owner, $tenant);

        Material::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Фанера',
            'unit' => 'лист',
            'stock_qty' => 3,
            'min_stock_qty' => 10,
        ]);
        Material::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Достаток',
            'unit' => 'м',
            'stock_qty' => 50,
            'min_stock_qty' => 10,
        ]);

        $storekeeper = $this->memberWithRole($tenant, ['stock.view' => 'all']);
        $storekeeper->update(['telegram_chat_id' => '777']);

        $this->postJson('/telegram/webhook', ['message' => $this->message('/stock')], [
            'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
        ])->assertOk();

        $text = $this->transport->to('777')[0];

        $this->assertStringContainsString('Ниже минимума', $text);
        $this->assertStringContainsString('Фанера — 3 лист', $text);
        $this->assertStringNotContainsString('Достаток', $text);
    }

    public function test_the_bot_being_blocked_unlinks_the_user(): void
    {
        [$owner] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '777']);

        // The transport is blocked by the user: 403 (§15.5.4).
        $this->transport->nextError = new \App\Services\Telegram\TelegramTransportException('Forbidden', 403);

        $this->postJson('/telegram/webhook', ['message' => $this->message('/help')], [
            'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
        ])->assertOk();

        $this->assertNull($owner->refresh()->telegram_chat_id);
    }

    public function test_the_not_linked_user_gets_the_help_too(): void
    {
        // The chat of a stranger: /today without the link.
        $this->postJson('/telegram/webhook', ['message' => $this->message('/today', '999')], [
            'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
        ])->assertOk();

        $this->assertStringContainsString('Сначала подключите Telegram', $this->transport->to('999')[0]);
    }
}
