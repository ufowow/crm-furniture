<?php

namespace Tests\Concerns;

use App\Models\Client;
use App\Models\Material;
use App\Models\Operation;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductLine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OperationService;

trait CreatesOrders
{
    /**
     * A product priced by the tech card: 2 m of the material × 1000 ₽ and
     * 2 h of «Работа» × 1000 ₽ = 4400 ₽ cost (with the 10 % overhead),
     * recommended price 5750 ₽ (30 % markup rounded up to the 50 ₽ step).
     *
     * @return array{0: Product, 1: Material}
     */
    protected function createPricedProduct(Tenant $tenant, float $stockQty = 100): array
    {
        $material = Material::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Труба 40×40',
            'unit' => 'м',
            'price' => 100000,
            'stock_qty' => $stockQty,
        ]);

        $product = Product::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Стол',
            'markup_percent' => 30,
        ]);

        $this->addMaterialLine($product, $material->id, 2);
        $this->addWorkLine($product, $tenant, 2);

        return [$product, $material];
    }

    /**
     * An order created through the API on behalf of the user.
     *
     * @param  list<array{product_id: int, qty: float}>  $items
     * @param  array<string, mixed>  $extra
     */
    protected function createOrder(User $user, Tenant $tenant, array $items, array $extra = []): Order
    {
        $this->actAsMember($user, $tenant)
            ->postJson('/orders', $extra + [
                'client_id' => Client::factory()->create(['tenant_id' => $tenant->id])->id,
                'items' => $items,
            ])
            ->assertCreated();

        return Order::query()->where('tenant_id', $tenant->id)->latest('id')->firstOrFail();
    }

    /**
     * A product sold by the cost: the order with no profit (spec §5 rule 4),
     * the source of a low-margin order in the report tests.
     */
    protected function cheapProduct(Tenant $tenant): Product
    {
        [, $material] = $this->createPricedProduct($tenant);

        $cheap = Product::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Стол по себестоимости',
            'markup_percent' => 0,
        ]);
        $this->addMaterialLine($cheap, $material->id, 2);
        $this->addWorkLine($cheap, $tenant, 2);

        return $cheap;
    }

    /**
     * Moves the order into «В работе»: the write-off trigger fires, the fact
     * of the order is recorded (addendum №1 §2.3).
     */
    protected function writeoffOrder(User $user, Tenant $tenant, Order $order): void
    {
        $inProgress = $tenant->orderStatuses()->where('key', 'in_progress')->firstOrFail();

        $this->actAsMember($user, $tenant)
            ->postJson("/orders/{$order->id}/status", ['status_id' => $inProgress->id])
            ->assertOk();
    }

    /**
     * The system operation «Работа» of the workspace (addendum №1 §1.4).
     */
    protected function workOperation(Tenant $tenant): Operation
    {
        return app(OperationService::class)->ensureWorkOperation($tenant);
    }

    protected function addMaterialLine(Product $product, int $materialId, float $qty, int $position = 0): ProductLine
    {
        return $product->lines()->create([
            'line_type' => ProductLine::TYPE_MATERIAL,
            'material_id' => $materialId,
            'qty' => $qty,
            'position' => $position,
        ]);
    }

    protected function addOperationLine(Product $product, int $operationId, float $qty, int $position = 0): ProductLine
    {
        return $product->lines()->create([
            'line_type' => ProductLine::TYPE_OPERATION,
            'operation_id' => $operationId,
            'qty' => $qty,
            'position' => $position,
        ]);
    }

    /**
     * The hours of work of the tech card: a line of the «Работа» operation.
     */
    protected function addWorkLine(Product $product, Tenant $tenant, float $hours, int $position = 0): ProductLine
    {
        return $this->addOperationLine($product, $this->workOperation($tenant)->id, $hours, $position);
    }
}
