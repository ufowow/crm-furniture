<?php

namespace Tests\Feature\Telegram;

use App\Jobs\SendTelegramNotification;
use App\Models\Material;
use App\Models\Notification;
use App\Models\NotificationPref;
use App\Models\Product;
use App\Models\PriceChange;
use App\Services\NotificationPrefsService;
use App\Services\PriceChangeService;
use App\Services\Telegram\MessageRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\Support\FakeTelegramTransport;
use Tests\TestCase;

/**
 * The margin drop alert (spec §5 rule 10, §15.2): the growth of the price
 * of a material by `price_alert_percent` and more makes the cost of the
 * fixed-price products higher — the margin below the threshold of the
 * workspace raises the financial event. The «auto» products follow the cost
 * themselves — no warning; without the setting — no alert at all.
 */
class PriceMarginDropTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    protected FakeTelegramTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new FakeTelegramTransport;
        $this->app->instance(\App\Services\Telegram\TelegramTransport::class, $this->transport);
    }

    private function workOne(int $id): void
    {
        (new SendTelegramNotification($id))->handle(
            $this->transport,
            app(MessageRenderer::class),
            app(NotificationPrefsService::class),
        );
    }

    /**
     * The workspace with the alert of 20 %: the product «2 м of the pipe»
     * sold at a fixed price of 5000 ₽; the material of 1300 ₽ makes the cost
     * 5060 ₽ — the margin is negative, below the threshold of 20 %.
     */
    private function workspaceWithFixedProduct(array $settings = ['price_alert_percent' => 20]): array
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);
        $tenant->update(['settings' => $settings]);

        // The journal rows of the prices take the workspace from the context.
        $this->setTenantContext($owner, $tenant);

        [$product, $material] = $this->createPricedProduct($tenant);
        $product->update(['price_mode' => Product::PRICE_MODE_FIXED, 'fixed_price' => 500000]);

        return [$owner, $tenant, $product, $material];
    }

    public function test_the_fixed_product_with_the_low_margin_raises_the_financial_event(): void
    {
        [$owner, $tenant, $product, $material] = $this->workspaceWithFixedProduct();

        app(PriceChangeService::class)->apply($material, 130000, PriceChange::SOURCE_RECEIPT, null);

        $notification = Notification::query()->where('event_code', 'price.margin_drop')->sole();

        // The financial event (§15.1.4): the flag is in the payload.
        $this->assertTrue($notification->isFinancial());
        $this->assertSame($owner->id, $notification->user_id);

        $this->workOne($notification->id);

        $text = $this->transport->to('100')[0];
        $this->assertStringContainsString('Маржа упала ниже порога', $text);
        $this->assertStringContainsString('на 30 %', $text);
        $this->assertStringContainsString('«Стол»: -1.2 %', $text);
    }

    public function test_the_auto_product_is_silent(): void
    {
        [$owner, $tenant, $product, $material] = $this->workspaceWithFixedProduct();

        // «auto»: the sale price follows the cost (rule 10) — no alert.
        $product->update(['price_mode' => Product::PRICE_MODE_AUTO]);

        app(PriceChangeService::class)->apply($material, 130000, PriceChange::SOURCE_RECEIPT, null);

        $this->assertSame(0, Notification::query()->where('event_code', 'price.margin_drop')->count());
        $this->assertSame(0, $this->transport->count());
    }

    public function test_the_growth_below_the_alert_is_silent(): void
    {
        [$owner, $tenant] = $this->workspaceWithFixedProduct();
        [$product, $material] = $this->createPricedProduct($tenant);
        $product->update(['price_mode' => Product::PRICE_MODE_FIXED, 'fixed_price' => 500000]);

        // +19 % is below the alert of 20 %.
        app(PriceChangeService::class)->apply($material, 119000, PriceChange::SOURCE_RECEIPT, null);

        $this->assertSame(0, Notification::query()->where('event_code', 'price.margin_drop')->count());
    }

    public function test_without_the_setting_in_the_workspace_there_is_no_alert(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);
        $this->setTenantContext($owner, $tenant);

        [$product, $material] = $this->createPricedProduct($tenant);
        $product->update(['price_mode' => Product::PRICE_MODE_FIXED, 'fixed_price' => 500000]);

        // price_alert_percent is not set (null) — the alert is off (rule 10).
        app(PriceChangeService::class)->apply($material, 200000, PriceChange::SOURCE_RECEIPT, null);

        $this->assertSame(0, Notification::query()->where('event_code', 'price.margin_drop')->count());
    }

    public function test_the_financial_pref_off_silences_the_alert(): void
    {
        [$owner, $tenant] = $this->workspaceWithFixedProduct();
        [$product, $material] = $this->createPricedProduct($tenant);
        $product->update(['price_mode' => Product::PRICE_MODE_FIXED, 'fixed_price' => 500000]);

        app(NotificationPrefsService::class)
            ->set($owner, $tenant, 'price.margin_drop', NotificationPref::MODE_OFF);

        app(PriceChangeService::class)->apply($material, 130000, PriceChange::SOURCE_RECEIPT, null);

        $this->assertSame(0, Notification::query()->where('event_code', 'price.margin_drop')->count());
    }
}
