<?php

namespace Tests\Feature\Documents;

use App\Models\Client;
use App\Models\Document;
use App\Models\Order;
use App\Services\DocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * HTML screens of documents (spec §8.5): the list with the order filter, the
 * preview as the clean rendered template body, the PDF download, the sending
 * stub and the templates editor. The screens follow documents.view — the
 * executor has no documents.view in the preset (spec §6.4), so the documents
 * with their sums are closed for him entirely (criterion 11.5).
 */
class DocumentScreensTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    private function invoiceDocument(array $workspace, Order $order): Document
    {
        [$owner, $tenant] = $workspace;

        return app(DocumentService::class)->generate(
            $order,
            $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail(),
            $owner,
        );
    }

    public function test_the_documents_screen_lists_documents_with_the_links(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $document = $this->invoiceDocument($workspace, $order);

        $this->actAsMember($owner, $tenant)
            ->get('/documents')
            ->assertOk()
            ->assertSee('Документы')
            ->assertSee('СЧ-000001')
            ->assertSee('Счёт')
            ->assertSee(route('orders.show', $order->id))
            ->assertSee(route('documents.show', $document->id), false)
            ->assertSee(route('documents.pdf', $document->id), false)
            ->assertSee(route('documents.send', $document->id), false)
            ->assertSee(route('documents.destroy', $document->id), false)
            ->assertSee(route('documents.templates.index'))
            ->assertSee('не отправлен');
    }

    public function test_the_order_filter_shows_the_badge_and_restricts_the_list(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $otherOrder = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $document = $this->invoiceDocument($workspace, $order);
        $this->invoiceDocument($workspace, $otherOrder);

        $this->actAsMember($owner, $tenant)
            ->get('/documents?order_id='.$order->id)
            ->assertOk()
            ->assertSee('Заказ '.$order->number)
            ->assertSee('Сбросить')
            ->assertSee('СЧ-000001')
            ->assertDontSee('СЧ-000002');
    }

    public function test_templates_screen_lists_templates_and_marks_the_default(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->get('/documents/templates')
            ->assertOk()
            ->assertSee('Шаблоны документов')
            ->assertSee('Счёт на оплату')
            ->assertSee('Акт выполненных работ')
            ->assertSee('по умолчанию')
            ->assertSee('Новый шаблон')
            ->assertSee('HTML шаблона');
    }

    public function test_templates_are_read_only_without_documents_generate(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        // The accountant sees the documents and their forms, but does not edit them.
        $accountant = $this->addMember($tenant, $this->roleByName($tenant, 'Бухгалтер'));

        $this->actAsMember($accountant, $tenant)
            ->get('/documents/templates')
            ->assertOk()
            ->assertSee('Счёт на оплату')
            ->assertDontSee('Новый шаблон')
            ->assertDontSee('HTML шаблона');

        $this->actAsMember($accountant, $tenant)
            ->post('/documents/templates', [
                'type' => 'act',
                'name' => 'Свой акт',
                'body' => '<p>Акт</p>',
            ])
            ->assertForbidden();

        $this->actAsMember($accountant, $tenant)
            ->delete('/documents/templates/'.$tenant->documentTemplates()->firstOrFail()->id)
            ->assertForbidden();
    }

    public function test_generation_from_the_order_card_redirects_back_to_the_card(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $templateId = $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail()->id;

        $this->actAsMember($owner, $tenant)
            ->post("/orders/{$order->id}/documents", ['template_id' => $templateId])
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHas('success');

        $document = Document::query()->sole();

        $this->actAsMember($owner, $tenant)
            ->get("/orders/{$order->id}")
            ->assertOk()
            ->assertSee('Документы')
            ->assertSee('СЧ-000001')
            ->assertSee('Сгенерировать')
            ->assertSee(route('documents.show', $document->id), false)
            ->assertSee(route('documents.pdf', $document->id), false);
    }

    public function test_the_preview_returns_the_clean_html_of_the_document(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        [$product] = $this->createPricedProduct($tenant);
        $client = Client::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Иван Петров']);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 2]], [
            'client_id' => $client->id,
        ]);
        $document = $this->invoiceDocument($workspace, $order);

        $preview = $this->actAsMember($owner, $tenant)
            ->get("/documents/{$document->id}");

        $preview->assertOk();
        $this->assertStringContainsString('text/html; charset=UTF-8', $preview->headers->get('Content-Type'));
        // The body of the template is rendered as is, without the layout of the screens.
        $this->assertStringNotContainsString('<x-app-layout', $preview->getContent());
        $this->assertStringContainsString($order->number, $preview->getContent());
        $this->assertStringContainsString('Иван Петров', $preview->getContent());
        $this->assertStringContainsString('11 500,00', $preview->getContent());
    }

    public function test_the_pdf_is_downloaded_from_the_screen(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $document = $this->invoiceDocument($workspace, $order);

        $download = $this->actAsMember($owner, $tenant)
            ->get("/documents/{$document->id}/pdf");

        $download->assertOk();
        $this->assertStringStartsWith('%PDF', $download->streamedContent());
        $this->assertStringContainsString('attachment; filename=', $download->headers->get('Content-Disposition'));
    }

    public function test_send_marks_the_document_and_the_screen_shows_it(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $document = $this->invoiceDocument($workspace, $order);

        $this->actAsMember($owner, $tenant)
            ->post("/documents/{$document->id}/send")
            ->assertRedirect(route('documents.index'))
            ->assertSessionHas('success');

        $this->assertNotNull($document->fresh()->sent_at);

        $this->actAsMember($owner, $tenant)
            ->get('/documents')
            ->assertOk()
            ->assertSee('отправлен')
            ->assertDontSee('не отправлен');
    }

    public function test_the_document_is_deleted_from_the_screen(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $document = $this->invoiceDocument($workspace, $order);

        $this->actAsMember($owner, $tenant)
            ->delete("/documents/{$document->id}")
            ->assertRedirect(route('documents.index'))
            ->assertSessionHas('success');

        $this->assertSame(0, Document::query()->count());
    }

    public function test_the_executor_cannot_open_the_documents_screen(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        // The preset «Исполнитель» has no documents.view (spec §6.4): the documents
        // contain the sums of the order, so the whole screen is closed for him.
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));

        $this->actAsMember($executor, $tenant)
            ->get('/documents')
            ->assertForbidden();
    }
}
