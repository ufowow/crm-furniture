<?php

namespace Tests\Feature\Catalog;

use App\Models\Client;
use App\Models\Material;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Isolation of workspace data (spec criterion 11.7): a member of workspace B
 * gets neither through the API nor by a direct link to records of workspace A.
 */
class CatalogIsolationTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    public function test_workspace_b_sees_no_catalog_data_of_workspace_a(): void
    {
        [$ownerA, $tenantA] = $this->createWorkspace();
        [$ownerB, $tenantB] = $this->createWorkspace();

        $client = Client::factory()->create(['tenant_id' => $tenantA->id, 'name' => 'Клиент мастерской А']);
        $material = Material::factory()->create(['tenant_id' => $tenantA->id, 'name' => 'Труба мастерской А', 'price' => 99000]);
        $product = Product::factory()->create(['tenant_id' => $tenantA->id, 'name' => 'Изделие мастерской А']);
        $this->addMaterialLine($product, $material->id, 1);
        StockMovement::create(['tenant_id' => $tenantA->id, 'material_id' => $material->id, 'qty' => 5, 'reason' => 'purchase']);

        foreach ([
            '/clients' => 'Клиент мастерской А',
            '/materials' => 'Труба мастерской А',
            '/products' => 'Изделие мастерской А',
            '/stock' => 'Труба мастерской А',
        ] as $url => $foreignName) {
            $this->actAsMember($ownerB, $tenantB)
                ->getJson($url)
                ->assertOk()
                ->assertJsonMissing(['name' => $foreignName]);
        }

        $this->assertNothingOfAIsReachable($ownerB, $tenantB, $client, $material, $product);
        $this->assertSame('Клиент мастерской А', $client->fresh()->name);
        $this->assertSame(99000, $material->fresh()->price);
    }

    public function test_queries_of_workspace_b_return_no_records_of_workspace_a(): void
    {
        [$ownerA, $tenantA] = $this->createWorkspace();
        [$ownerB, $tenantB] = $this->createWorkspace();

        Client::factory()->count(2)->create(['tenant_id' => $tenantA->id]);
        Material::factory()->count(2)->create(['tenant_id' => $tenantA->id]);
        Product::factory()->count(2)->create(['tenant_id' => $tenantA->id]);

        $membershipB = $ownerB->memberships()->where('tenant_id', $tenantB->id)->firstOrFail();
        app(TenantContext::class)->setMembership($membershipB);

        $this->assertSame(0, Client::count());
        $this->assertSame(0, Material::count());
        $this->assertSame(0, Product::count());
    }

    private function assertNothingOfAIsReachable(
        User $ownerB,
        Tenant $tenantB,
        Client $client,
        Material $material,
        Product $product,
    ): void {
        $this->actAsMember($ownerB, $tenantB)
            ->patchJson("/clients/{$client->id}", ['name' => 'Переименовано извне'])
            ->assertNotFound();

        $this->actAsMember($ownerB, $tenantB)
            ->deleteJson("/clients/{$client->id}")
            ->assertNotFound();

        $this->actAsMember($ownerB, $tenantB)
            ->patchJson("/materials/{$material->id}", ['name' => 'Переименовано извне', 'unit' => 'м', 'price' => 1])
            ->assertNotFound();

        $this->actAsMember($ownerB, $tenantB)
            ->patchJson("/products/{$product->id}", ['name' => 'Переименовано извне'])
            ->assertNotFound();

        // The material of another workspace is not even a valid movement target.
        $this->actAsMember($ownerB, $tenantB)
            ->postJson('/stock/receive', ['material_id' => $material->id, 'qty' => 10])
            ->assertStatus(422);

        // …and not a valid subject of the price recalculation either.
        $this->actAsMember($ownerB, $tenantB)
            ->postJson('/products/calculate', ['product_id' => $product->id, 'markup' => 50])
            ->assertStatus(422);
    }
}
