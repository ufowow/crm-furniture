<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentTemplate;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Templates of the workspace (spec §4.3): the defaults of a new workspace,
 * the editing by documents.generate, the reading by documents.view.
 */
class DocumentTemplatesTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    public function test_the_workspace_creation_creates_the_two_default_templates(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post('/tenants', ['name' => 'Цех', 'industry_preset' => 'metalworking'])
            ->assertRedirect();

        $tenant = Tenant::query()->where('name', 'Цех')->sole();

        $templates = $tenant->documentTemplates()->orderBy('type')->get();

        $this->assertSame(
            [DocumentTemplate::TYPE_ACT, DocumentTemplate::TYPE_INVOICE],
            $templates->pluck('type')->all(),
        );
        $this->assertSame(
            ['Акт выполненных работ', 'Счёт на оплату'],
            $templates->pluck('name')->all(),
        );
        $this->assertTrue($templates->pluck('is_default')->every(fn (bool $isDefault) => $isDefault));

        // The bodies carry the placeholders and the Cyrillic-capable font of dompdf.
        foreach ($templates as $template) {
            $this->assertStringContainsString('<tbody>{{items.rows}}</tbody>', $template->body);
            $this->assertStringContainsString('{{order.total}}', $template->body);
            $this->assertStringContainsString('{{order.balance_due}}', $template->body);
            $this->assertStringContainsString('DejaVu Sans', $template->body);
        }
    }

    public function test_owner_sees_the_templates_of_the_workspace(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->getJson('/documents/templates')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', DocumentTemplate::TYPE_ACT);
    }

    public function test_member_without_documents_view_cannot_see_the_templates(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));

        $this->actAsMember($member, $tenant)
            ->getJson('/documents/templates')
            ->assertForbidden();
    }

    public function test_member_with_documents_generate_can_create_a_template(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->postJson('/documents/templates', [
                'type' => DocumentTemplate::TYPE_INVOICE,
                'name' => 'Счёт с логотипом',
                'body' => '<h1>{{order.number}}</h1>',
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Счёт с логотипом')
            ->assertJsonPath('data.is_default', false);

        $this->assertSame(3, $tenant->documentTemplates()->count());
    }

    public function test_the_default_mark_moves_to_the_new_template_of_the_type(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->postJson('/documents/templates', [
                'type' => DocumentTemplate::TYPE_ACT,
                'name' => 'Акт свой',
                'body' => '<h1>Акт {{order.number}}</h1>',
                'is_default' => true,
            ])
            ->assertCreated();

        $defaults = $tenant->documentTemplates()
            ->where('type', DocumentTemplate::TYPE_ACT)
            ->where('is_default', true)
            ->get();

        $this->assertSame(1, $defaults->count());
        $this->assertSame('Акт свой', $defaults->sole()->name);
    }

    public function test_member_with_documents_generate_can_edit_a_template(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $template = $tenant->documentTemplates()->where('type', DocumentTemplate::TYPE_ACT)->firstOrFail();

        $this->actAsMember($owner, $tenant)
            ->patchJson("/documents/templates/{$template->id}", [
                'type' => DocumentTemplate::TYPE_ACT,
                'name' => 'Акт по форме заказчика',
                'body' => '<p>{{client.name}}</p>',
                'is_default' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Акт по форме заказчика');
    }

    public function test_a_template_of_another_workspace_is_not_editable(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [, $otherTenant] = $this->createWorkspace();

        $foreignTemplate = DocumentTemplate::query()->withoutGlobalScopes()
            ->where('tenant_id', $otherTenant->id)->firstOrFail();

        $this->actAsMember($owner, $tenant)
            ->patchJson("/documents/templates/{$foreignTemplate->id}", [
                'type' => DocumentTemplate::TYPE_ACT,
                'name' => 'Взлом',
                'body' => '<p>x</p>',
            ])
            ->assertNotFound();

        $this->assertSame('Акт выполненных работ', $foreignTemplate->fresh()->name);
    }

    public function test_deleting_the_template_keeps_the_generated_documents(): void
    {
        Storage::fake('local');
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $template = $tenant->documentTemplates()->where('type', DocumentTemplate::TYPE_INVOICE)->firstOrFail();

        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/documents", ['template_id' => $template->id])
            ->assertCreated();

        $this->actAsMember($owner, $tenant)
            ->deleteJson("/documents/templates/{$template->id}")
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        // The soft-deleted template and the documents of the workspace remain.
        $this->assertSoftDeleted($template);
        $this->assertSame(1, $tenant->documents()->count());
    }
}
