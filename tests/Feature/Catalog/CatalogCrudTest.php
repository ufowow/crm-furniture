<?php

namespace Tests\Feature\Catalog;

use App\Models\Client;
use App\Models\Material;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Happy path of the stage 3 screens over the API (spec §4.2, §8).
 */
class CatalogCrudTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_client_is_created_updated_and_soft_deleted(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->postJson('/clients', [
                'name' => 'Иван Петров',
                'phone' => '+7 900 000-00-00',
                'email' => 'ivan@example.com',
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Иван Петров')
            ->assertJsonPath('data.phone', '+7 900 000-00-00');

        $client = Client::query()->where('tenant_id', $tenant->id)->sole();

        $this->actAsMember($owner, $tenant)->getJson('/clients')->assertOk()->assertJsonCount(1, 'data');

        $this->actAsMember($owner, $tenant)
            ->patchJson("/clients/{$client->id}", ['name' => 'Иван Петров', 'note' => 'постоянный клиент'])
            ->assertOk();

        $this->assertSame('постоянный клиент', $client->fresh()->note);

        $this->actAsMember($owner, $tenant)->deleteJson("/clients/{$client->id}")->assertOk();
        $this->assertSoftDeleted($client);
    }

    public function test_client_requires_a_name(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->postJson('/clients', ['phone' => '+7 900 000-00-00'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_material_is_created_with_an_initial_purchase(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $response = $this->actAsMember($owner, $tenant)
            ->postJson('/materials', [
                'name' => 'Труба 40×40',
                'unit' => 'м',
                'price' => 25000,
                'stock_qty' => 12.5,
                'min_stock_qty' => 5,
                'lot_size' => 6,
            ])
            ->assertCreated();

        $this->assertEquals(12.5, $response->json('data.stock_qty'));
        $this->assertFalse($response->json('data.is_low'));
        $this->assertSame(25000, $response->json('data.price'));

        $material = Material::query()->where('tenant_id', $tenant->id)->sole();

        $this->assertSame(12.5, (float) $material->stock_qty);
        $this->assertSame(25000, $material->price);

        // The initial balance is recorded as a movement so the history stays complete.
        $movement = $material->movements()->sole();
        $this->assertSame(StockMovement::REASON_PURCHASE, $movement->reason);
        $this->assertSame(12.5, (float) $movement->qty);
        $this->assertSame($owner->id, $movement->created_by);
    }

    public function test_stock_receive_and_manual_adjustment_are_recorded(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_qty' => 2, 'unit' => 'м']);

        $response = $this->actAsMember($owner, $tenant)
            ->postJson('/stock/receive', ['material_id' => $material->id, 'qty' => 5])
            ->assertOk();

        $this->assertEquals(7.0, $response->json('data.stock_qty'));
        $this->assertSame('purchase', $response->json('movement.reason'));

        $this->assertSame(7.0, (float) $material->fresh()->stock_qty);

        $response = $this->actAsMember($owner, $tenant)
            ->postJson('/stock/adjust', ['material_id' => $material->id, 'qty' => -2, 'comment' => 'брак'])
            ->assertOk();

        $this->assertEquals(5.0, $response->json('data.stock_qty'));
        $this->assertSame('manual', $response->json('movement.reason'));

        $movement = $material->movements()->where('reason', 'manual')->sole();
        $this->assertSame(-2.0, (float) $movement->qty);
        $this->assertSame('брак', $movement->comment);
        $this->assertSame($owner->id, $movement->created_by);
    }

    public function test_manual_adjustment_below_zero_is_rejected(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_qty' => 2]);

        $this->actAsMember($owner, $tenant)
            ->postJson('/stock/adjust', ['material_id' => $material->id, 'qty' => -5])
            ->assertStatus(422)
            ->assertJsonValidationErrors('qty');

        $this->assertSame(2.0, (float) $material->fresh()->stock_qty);
    }

    public function test_material_stock_qty_is_not_editable_directly(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_qty' => 4, 'unit' => 'м', 'price' => 1000]);

        $this->actAsMember($owner, $tenant)
            ->patchJson("/materials/{$material->id}", [
                'name' => 'Труба 40×40',
                'unit' => 'м',
                'price' => 2000,
                'min_stock_qty' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('data.price', 2000);

        $this->assertSame(4.0, (float) $material->fresh()->stock_qty);
        $this->assertSame(2000, $material->fresh()->price);
        $this->assertSame(0, $material->movements()->count());
    }

    public function test_product_with_composition_is_created_and_calculated(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Труба 40×40', 'price' => 100000, 'unit' => 'м']);

        $this->actAsMember($owner, $tenant)
            ->postJson('/products', [
                'name' => 'Кресло',
                'description' => 'Каркас из трубы',
                'labor_hours' => 2,
                'markup_percent' => 30,
                'materials' => [['material_id' => $material->id, 'qty' => 2]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Кресло')
            ->assertJsonPath('data.cost', 440000)
            ->assertJsonPath('data.price', 575000);

        $product = Product::query()->where('tenant_id', $tenant->id)->sole();
        $this->assertSame([$material->id], $product->materials()->pluck('materials.id')->all());
        $this->assertSame(2.0, (float) $product->materials()->first()->pivot->qty);

        $item = $this->actAsMember($owner, $tenant)->getJson('/products')->assertOk()->json('data.0');

        $this->assertSame('Труба 40×40', $item['composition'][0]['name']);
        $this->assertEquals(2.0, $item['composition'][0]['qty']);
        $this->assertSame(200000, $item['composition'][0]['cost']);
        $this->assertSame(575000, $item['price']);
    }

    /**
     * Regression: the HTML form (not JSON) — the rows of the composition are
     * submitted with explicit indices materials[0][material_id] + materials[0][qty].
     * A markup with auto-index [] (materials[][material_id]) split the pairs
     * into adjacent subarrays and the creation always failed validation.
     */
    public function test_product_is_created_from_html_form_with_composition_rows(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $frame = Material::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Труба 40×40', 'price' => 100000]);
        $paint = Material::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Краска', 'price' => 5000]);

        $response = $this->actAsMember($owner, $tenant)
            ->post('/products', [
                'name' => 'Стол',
                'labor_hours' => 1,
                'markup_percent' => 30,
                'materials' => [
                    ['material_id' => $frame->id, 'qty' => 2],
                    ['material_id' => $paint->id, 'qty' => 0.5],
                ],
            ]);

        $response->assertRedirect(route('products.index'));

        $product = Product::query()->where('tenant_id', $tenant->id)->sole();
        $this->assertSame('Стол', $product->name);
        $this->assertSame(2, $product->materials()->count());
        $this->assertSame(0.5, (float) $product->materials()->where('materials.id', $paint->id)->first()->pivot->qty);
    }

    public function test_product_composition_is_updated(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $pipe = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => 100000]);
        $paint = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => 5000]);
        $product = Product::factory()->create(['tenant_id' => $tenant->id]);
        $product->materials()->attach($pipe->id, ['qty' => 1]);

        $this->actAsMember($owner, $tenant)
            ->patchJson("/products/{$product->id}", [
                'name' => $product->name,
                'labor_hours' => 0,
                'materials' => [['material_id' => $pipe->id, 'qty' => 2], ['material_id' => $paint->id, 'qty' => 0.5]],
            ])
            ->assertOk();

        $product = $product->fresh('materials');
        $this->assertSame(2, $product->materials->count());
        $this->assertSame(200000 + 2500, $this->materialsCost($product));
    }

    public function test_markup_slider_recalculates_price_without_saving(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => 100000]);
        $product = Product::factory()->create(['tenant_id' => $tenant->id, 'labor_hours' => 2, 'markup_percent' => 30]);
        $product->materials()->attach($material->id, ['qty' => 2]);

        // cost = 4400 ₽; × 1.1 = 4840 ₽ → rounded up to 4850 ₽
        $this->actAsMember($owner, $tenant)
            ->postJson('/products/calculate', ['product_id' => $product->id, 'markup' => 10])
            ->assertOk()
            ->assertJsonPath('data.price', 485000);

        $this->assertSame(30.0, (float) $product->fresh()->markup_percent);
    }

    public function test_calculation_for_a_draft_product_without_saving(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => 100000]);

        $this->actAsMember($owner, $tenant)
            ->postJson('/products/calculate', [
                'labor_hours' => 1,
                'materials' => [['material_id' => $material->id, 'qty' => 1.5]],
                'markup' => 20,
            ])
            ->assertOk()
            ->assertJsonPath('data.materials', 150000)
            ->assertJsonPath('data.labor', 100000)
            ->assertJsonPath('data.cost', 275000)
            ->assertJsonPath('data.price', 330000);

        $this->assertSame(0, Product::query()->count());
    }

    public function test_product_photo_is_stored_on_the_public_disk(): void
    {
        Storage::fake('public');
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->postJson('/products', [
                'name' => 'Кресло',
                'photo' => UploadedFile::fake()->image('kreslo.jpg'),
            ])
            ->assertCreated();

        $product = Product::query()->where('tenant_id', $tenant->id)->sole();

        Storage::disk('public')->assertExists($product->photo_path);
        $this->assertStringStartsWith('products/', $product->photo_path);
    }

    public function test_workers_without_stock_rights_cannot_change_the_stock(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $material = Material::factory()->create(['tenant_id' => $tenant->id]);

        $this->actAsMember($member, $tenant)
            ->postJson('/stock/receive', ['material_id' => $material->id, 'qty' => 5])
            ->assertForbidden();

        $this->actAsMember($member, $tenant)
            ->postJson('/clients', ['name' => 'Тайный клиент'])
            ->assertForbidden();

        $this->assertSame(0, $material->movements()->count());
        $this->assertSame(0, Client::query()->count());
    }

    private function materialsCost(Product $product): int
    {
        return (int) $product->materials->sum(fn (Material $material) => (float) $material->pivot->qty * $material->price);
    }
}
