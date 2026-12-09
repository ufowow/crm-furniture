<?php

namespace Tests\Feature\Documents;

use App\Models\Order;
use App\Services\DocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The substitution of the placeholders into the template body (see
 * DECISIONS): the sums in roubles and the balance due = total − prepayment
 * (spec §5 rule 6, criterion 11.8).
 */
class DocumentRenderTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    /**
     * Two positions of «Стол» (5750 ₽ each) and a prepayment of 5000 ₽:
     * total 11500 ₽, balance due 6500 ₽.
     */
    private function orderWithTwoItems(array $ownerAndTenant): Order
    {
        [$owner, $tenant] = $ownerAndTenant;
        [$product] = $this->createPricedProduct($tenant);

        $order = $this->createOrder($owner, $tenant, [
            ['product_id' => $product->id, 'qty' => 1],
            ['product_id' => $product->id, 'qty' => 1],
        ], ['prepayment' => 500000, 'note' => 'Доставка после 18:00']);

        $order->client->update([
            'phone' => '+7 900 000-00-00',
            'email' => 'zakaz@example.com',
        ]);

        return $order;
    }

    public function test_placeholders_are_substituted_with_the_order_data(): void
    {
        [$owner, $tenant] = $workspace = $this->createWorkspace();
        $order = $this->orderWithTwoItems($workspace);
        $template = $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail();

        $html = app(DocumentService::class)->renderTemplate($template, $order);

        $this->assertStringContainsString('Счёт на оплату № '.$order->number, $html);
        $this->assertStringContainsString($tenant->name, $html);
        $this->assertStringContainsString($order->client->name, $html);
        $this->assertStringContainsString('+7 900 000-00-00', $html);
        $this->assertStringContainsString('zakaz@example.com', $html);
        $this->assertStringContainsString('Дата: '.now()->format('d.m.Y'), $html);
        $this->assertStringContainsString('Доставка после 18:00', $html);
        $this->assertStringNotContainsString('{{', $html);
    }

    public function test_sums_are_rendered_in_roubles_with_the_balance_due(): void
    {
        [$owner, $tenant] = $workspace = $this->createWorkspace();
        $order = $this->orderWithTwoItems($workspace);
        $template = $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail();

        $html = app(DocumentService::class)->renderTemplate($template, $order);

        $this->assertStringContainsString('11 500,00 ₽', $html); // total
        $this->assertStringContainsString('5 000,00 ₽', $html); // prepayment
        // The balance due: total − prepayment (spec §5 rule 6, criterion 11.8).
        $this->assertStringContainsString('6 500,00 ₽', $html);
        $this->assertStringNotContainsString('11500', $html);
    }

    public function test_items_rows_become_the_rows_of_the_table(): void
    {
        [$owner, $tenant] = $workspace = $this->createWorkspace();
        $order = $this->orderWithTwoItems($workspace);
        $template = $tenant->documentTemplates()->where('type', 'act')->firstOrFail();

        $html = app(DocumentService::class)->renderTemplate($template, $order);

        $this->assertSame(2, substr_count($html, '<tr><td>Стол</td>'));
        // Every row: name, qty, unit price, row sum.
        $this->assertSame(2, substr_count(
            $html,
            '<tr><td>Стол</td><td>1</td><td class="amount">5 750,00 ₽</td><td class="amount">5 750,00 ₽</td></tr>',
        ));
        $this->assertStringContainsString('<tbody><tr><td>Стол</td>', $html);
    }

    public function test_a_fractional_qty_is_rendered_like_on_the_screens(): void
    {
        [$owner, $tenant] = $workspace = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 2.5]]);
        $template = $tenant->documentTemplates()->where('type', 'act')->firstOrFail();

        $html = app(DocumentService::class)->renderTemplate($template, $order);

        $this->assertStringContainsString('<td>2,5</td>', $html);
    }

    public function test_missing_values_become_empty_strings(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        // The order without a client and a due date.
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $order->update(['client_id' => null]);
        $template = $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail();

        $html = app(DocumentService::class)->renderTemplate($template, $order);

        $this->assertStringNotContainsString('{{', $html);
        $this->assertStringContainsString('К оплате:', $html);
    }
}
