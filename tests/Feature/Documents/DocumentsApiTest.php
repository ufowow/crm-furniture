<?php

namespace Tests\Feature\Documents;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\DocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Documents through the API (spec §8.5): generation by a template, the
 * sequential numbers, the PDF on the disk and its download, the sending stub
 * (criterion 11.8).
 */
class DocumentsApiTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    /**
     * The order of criterion 11.8: two positions and a prepayment of 5000 ₽
     * (total 11500 ₽, balance due 6500 ₽).
     */
    private function orderToInvoice(array $workspace): Order
    {
        [$owner, $tenant] = $workspace;
        [$product] = $this->createPricedProduct($tenant);

        return $this->createOrder($owner, $tenant, [
            ['product_id' => $product->id, 'qty' => 1],
            ['product_id' => $product->id, 'qty' => 1],
        ], ['prepayment' => 500000]);
    }

    private function invoiceTemplateId(Tenant $tenant): int
    {
        return $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail()->id;
    }

    public function test_owner_generates_the_invoice_and_downloads_the_pdf(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        $order = $this->orderToInvoice($workspace);

        $generated = $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/documents", ['template_id' => $this->invoiceTemplateId($tenant)])
            ->assertCreated()
            ->assertJsonPath('data.number', 'СЧ-000001')
            ->assertJsonPath('data.type', 'invoice')
            ->assertJsonPath('data.order_id', $order->id);

        $document = Document::query()->sole();

        $this->assertSame($order->id, $document->order_id);
        $this->assertSame($this->invoiceTemplateId($tenant), $document->template_id);
        $this->assertSame('documents/'.$tenant->id.'/СЧ-000001.pdf', $document->file_path);
        $this->assertNotNull($document->generated_at);
        $this->assertNull($document->sent_at);

        // The PDF is on the disk and is not empty.
        Storage::disk('local')->assertExists($document->file_path);
        $pdf = Storage::disk('local')->get($document->file_path);
        $this->assertGreaterThan(1000, strlen($pdf));
        $this->assertStringStartsWith('%PDF', $pdf);

        // The download gives the same file back.
        $downloaded = $this->actAsMember($owner, $tenant)
            ->get("/documents/{$document->id}/pdf");

        $downloaded->assertOk();
        // A streamed response: the content is taken out of the stream.
        $this->assertSame($pdf, $downloaded->streamedContent());
        $this->assertStringContainsString('attachment; filename=', $downloaded->headers->get('Content-Disposition'));

        $this->assertNotNull($generated->json('data.file_path'));
    }

    public function test_the_preview_shows_the_correct_sums(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        $order = $this->orderToInvoice($workspace);
        $document = app(DocumentService::class)
            ->generate($order, $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail(), $owner);

        $this->setTenantContext($owner, $tenant);

        $preview = $this->actingAs($owner)->get("/documents/{$document->id}");

        $preview->assertOk();
        $this->assertStringContainsString('11 500,00 ₽', $preview->getContent());
        $this->assertStringContainsString('6 500,00 ₽', $preview->getContent());
        $this->assertStringContainsString($order->number, $preview->getContent());
    }

    public function test_the_numbers_are_sequential_per_type_of_the_workspace(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        $order = $this->orderToInvoice($workspace);
        $act = $tenant->documentTemplates()->where('type', 'act')->firstOrFail();

        $generate = fn (int $templateId) => $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/documents", ['template_id' => $templateId]);

        $generate($this->invoiceTemplateId($tenant))->assertJsonPath('data.number', 'СЧ-000001');
        $generate($this->invoiceTemplateId($tenant))->assertJsonPath('data.number', 'СЧ-000002');
        $generate($act->id)->assertJsonPath('data.number', 'АКТ-000001');

        // Another workspace starts its own sequence.
        [$otherOwner, $otherTenant] = $this->createWorkspace();
        [$otherProduct] = $this->createPricedProduct($otherTenant);
        $otherOrder = $this->createOrder($otherOwner, $otherTenant, [['product_id' => $otherProduct->id, 'qty' => 1]]);

        $this->actAsMember($otherOwner, $otherTenant)
            ->postJson("/orders/{$otherOrder->id}/documents", ['template_id' => $this->invoiceTemplateId($otherTenant)])
            ->assertJsonPath('data.number', 'СЧ-000001');
    }

    public function test_the_generation_is_audited(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        $order = $this->orderToInvoice($workspace);

        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/documents", ['template_id' => $this->invoiceTemplateId($tenant)])
            ->assertCreated();

        $audit = AuditLog::query()->where('action', 'document.generated')->sole();

        $this->assertSame('document', $audit->entity);
        $this->assertSame(Document::query()->sole()->id, $audit->entity_id);
        $this->assertSame('СЧ-000001', $audit->diff['number']);
    }

    public function test_member_without_documents_generate_cannot_create_a_document(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        // The storekeeper sees the orders but has no document rights.
        $member = $this->addMember($tenant, $this->roleByName($tenant, 'Кладовщик'));
        $order = $this->orderToInvoice($workspace);

        $this->actAsMember($member, $tenant)
            ->postJson("/orders/{$order->id}/documents", ['template_id' => $this->invoiceTemplateId($tenant)])
            ->assertForbidden();

        $this->assertSame(0, Document::query()->count());
    }

    public function test_member_without_documents_view_cannot_download_the_pdf(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        $order = $this->orderToInvoice($workspace);
        $document = app(DocumentService::class)
            ->generate($order, $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail(), $owner);
        $member = $this->addMember($tenant, $this->roleByName($tenant, 'Кладовщик'));

        $this->actAsMember($member, $tenant)
            ->get("/documents/{$document->id}/pdf")
            ->assertForbidden();
    }

    public function test_send_marks_the_document_as_sent_and_is_audited(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        $order = $this->orderToInvoice($workspace);
        $document = app(DocumentService::class)
            ->generate($order, $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail(), $owner);

        $this->actAsMember($owner, $tenant)
            ->postJson("/documents/{$document->id}/send")
            ->assertOk()
            ->assertJsonPath('data.sent_at', $document->fresh()->sent_at?->toISOString());

        $this->assertNotNull($document->fresh()->sent_at);

        $audit = AuditLog::query()->where('action', 'document.sent')->sole();

        $this->assertSame('СЧ-000001', $audit->diff['number']);
    }

    public function test_member_without_documents_send_cannot_send(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        $order = $this->orderToInvoice($workspace);
        $document = app(DocumentService::class)
            ->generate($order, $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail(), $owner);
        $member = $this->addMember($tenant, $this->roleByName($tenant, 'Кладовщик'));

        $this->actAsMember($member, $tenant)
            ->postJson("/documents/{$document->id}/send")
            ->assertForbidden();

        $this->assertNull($document->fresh()->sent_at);
    }

    public function test_the_documents_of_the_order_can_be_listed_by_the_order_filter(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        $order = $this->orderToInvoice($workspace);
        [$otherProduct] = $this->createPricedProduct($tenant);
        $otherOrder = $this->createOrder($owner, $tenant, [['product_id' => $otherProduct->id, 'qty' => 1]]);

        $service = app(DocumentService::class);
        $invoice = $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail();
        $act = $tenant->documentTemplates()->where('type', 'act')->firstOrFail();
        $service->generate($order, $invoice, $owner);
        $service->generate($otherOrder, $invoice, $owner);
        $service->generate($order, $act, $owner);

        $this->actAsMember($owner, $tenant)
            ->getJson("/documents?order_id={$order->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actAsMember($owner, $tenant)
            ->getJson('/documents')
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_member_without_documents_view_cannot_list_the_documents(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));

        $this->actAsMember($member, $tenant)
            ->getJson('/documents')
            ->assertForbidden();
    }

    public function test_the_document_and_its_pdf_of_another_workspace_are_invisible(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        $order = $this->orderToInvoice($workspace);
        $document = app(DocumentService::class)
            ->generate($order, $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail(), $owner);

        [$foreignOwner, $foreignTenant] = $this->createWorkspace();

        $this->actAsMember($foreignOwner, $foreignTenant)
            ->getJson("/documents/{$document->id}")
            ->assertNotFound();

        $this->actAsMember($foreignOwner, $foreignTenant)
            ->get("/documents/{$document->id}/pdf")
            ->assertNotFound();

        $this->actAsMember($foreignOwner, $foreignTenant)
            ->getJson('/documents')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_the_deletion_of_the_document_removes_the_file_and_is_audited(): void
    {
        Storage::fake('local');
        $workspace = $this->createWorkspace();
        [$owner, $tenant] = $workspace;
        $order = $this->orderToInvoice($workspace);
        $document = app(DocumentService::class)
            ->generate($order, $tenant->documentTemplates()->where('type', 'invoice')->firstOrFail(), $owner);
        $path = $document->file_path;

        $this->actAsMember($owner, $tenant)
            ->deleteJson("/documents/{$document->id}")
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, Document::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'document.deleted')->count());
    }
}
