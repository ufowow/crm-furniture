<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\CustomFieldDef;
use App\Models\Material;
use App\Models\Operation;
use App\Models\Product;
use App\Models\ProductLine;
use App\Models\Tenant;
use App\Services\CostCalculator;
use App\Support\CustomFields;
use App\Support\TenantContext;
use App\Support\TenantSettings;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Products and services with their tech card (spec §4.2, addendum №1 §1.3)
 * and the cost calculation (spec §5). Cost fields of the JSON are returned
 * only with the matching rights (spec §6.3).
 */
class ProductController extends Controller
{
    use ResolvesWorkspace;

    public function __construct(
        protected TenantContext $context,
        protected CostCalculator $calculator,
        protected TenantSettings $settings,
    ) {}

    public function index(Request $request): JsonResponse|View
    {
        $this->requireTenant();

        $products = Product::query()->with(['lines.material', 'lines.operation'])->orderBy('name')->get();

        if ($request->wantsJson()) {
            return response()->json([
                'data' => $products->map(fn (Product $product) => $this->present($product, $request->user()))->all(),
            ]);
        }

        $user = $request->user();
        $editId = $request->integer('edit');
        $editing = $editId > 0 ? $products->firstWhere('id', $editId) : null;

        return view('products.index', [
            'items' => $products->map(fn (Product $product) => $this->present($product, $user))->all(),
            'editing' => $editing === null ? null : $this->present($editing, $user),
            'materials' => Material::query()->orderBy('name')->get(),
            'operations' => Operation::query()->where('is_active', true)->orderBy('name')->get(),
            // The custom fields of the product (spec §4.4).
            'fieldDefs' => CustomFields::defs($this->requireTenant(), CustomFieldDef::ENTITY_PRODUCT),
            'canEdit' => (bool) $user?->can('products.edit'),
            'canSeeCost' => (bool) $user?->fieldsCostVisible(),
            'canSeeProfit' => (bool) $user?->profitVisible(),
            'lowMarginThreshold' => $this->settings->lowMarginThresholdPercent(),
            'defaultMarkup' => $this->settings->defaultMarkupPercent(),
            'createMode' => (bool) $user?->can('products.edit') && $editing === null && $request->boolean('create'),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $data = $this->validateProduct($request, $tenant);

        $product = Product::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price_mode' => $data['price_mode'] ?? Product::PRICE_MODE_AUTO,
            'fixed_price' => $data['fixed_price'] ?? null,
            'markup_percent' => isset($data['markup_percent']) ? (float) $data['markup_percent'] : null,
            // The values of the custom fields (spec §4.4).
            'custom_fields' => CustomFields::values($tenant, CustomFieldDef::ENTITY_PRODUCT, $request),
        ]);

        $this->storePhoto($request, $product);
        $this->syncLines($product, $data);

        return $this->saved($request, $product, 'Изделие «:name» создано.', 201);
    }

    public function update(Request $request, Product $product): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $data = $this->validateProduct($request, $tenant);

        $product->update([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price_mode' => $data['price_mode'] ?? Product::PRICE_MODE_AUTO,
            'fixed_price' => $data['fixed_price'] ?? null,
            'markup_percent' => isset($data['markup_percent']) ? (float) $data['markup_percent'] : null,
            // The new values on top of the stored ones (spec §4.4).
            'custom_fields' => CustomFields::merge($product, CustomFields::values($tenant, CustomFieldDef::ENTITY_PRODUCT, $request)),
        ]);

        $this->storePhoto($request, $product);
        $this->syncLines($product, $data);

        return $this->saved($request, $product, 'Изделие «:name» сохранено.');
    }

    public function destroy(Request $request, Product $product): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $product->delete();

        if ($request->wantsJson()) {
            return response()->json(['data' => ['id' => $product->id, 'deleted' => true]]);
        }

        return redirect()->route('products.index')->with('success', __('Изделие «:name» удалено.', ['name' => $product->name]));
    }

    /**
     * Recalculation without saving — the markup slider of the product card
     * (spec §8.2, criterion 11.3). Accepts either a saved product
     * (`product_id`) or a draft (the material and operation rows of the
     * composition).
     */
    public function calculate(Request $request): JsonResponse
    {
        $tenant = $this->requireTenant();

        $data = $request->validate([
            'product_id' => ['nullable', Rule::exists('products', 'id')->where('tenant_id', $tenant->id)],
            'markup' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'materials' => ['nullable', 'array'],
            'materials.*.material_id' => ['required', 'integer', 'min:1'],
            'materials.*.qty' => ['required', 'numeric', 'gt:0'],
            'operations' => ['nullable', 'array'],
            'operations.*.operation_id' => ['required', 'integer', 'min:1'],
            'operations.*.qty' => ['required', 'numeric', 'gt:0'],
        ]);

        $product = $this->productForCalculation($data);

        $calculation = $this->calculator->calculate(
            $product,
            isset($data['markup']) ? (float) $data['markup'] : null,
        );

        return response()->json(['data' => $this->presentCalculation($calculation, $request->user())]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function productForCalculation(array $data): Product
    {
        $product = isset($data['product_id'])
            ? Product::query()->with(['lines.material', 'lines.operation'])->findOrFail((int) $data['product_id'])
            : new Product(['name' => '', 'markup_percent' => null, 'price_mode' => Product::PRICE_MODE_AUTO, 'fixed_price' => null]);

        $materials = $this->lineRows($data['materials'] ?? null, 'materials', 'material_id', 'Материал из состава не найден.');
        $operations = $this->lineRows($data['operations'] ?? null, 'operations', 'operation_id', 'Операция из состава не найдена.');

        if ($materials !== [] || $operations !== []) {
            $product->setRelation('lines', $this->draftLines($product->getKey(), $materials, $operations));
        }

        return $product;
    }

    /**
     * Rows of one composition block of the request as [{id, qty}]; every
     * material or operation must belong to the workspace (a system operation
     * and a contractor one are both allowed, addendum №1 §1.2).
     *
     * @return list<array{id: int, qty: float}>
     */
    protected function lineRows(mixed $rows, string $field, string $refKey, string $notFoundMessage): array
    {
        if (! is_array($rows) || $rows === []) {
            return [];
        }

        $parsed = [];

        foreach ($rows as $row) {
            $id = (int) ($row[$refKey] ?? 0);
            $qty = (float) ($row['qty'] ?? 0);

            if ($id < 1 || $qty <= 0) {
                throw ValidationException::withMessages([
                    $field => __('Укажите материал и его количество.'),
                ]);
            }

            $parsed[] = ['id' => $id, 'qty' => $qty];
        }

        $query = $refKey === 'material_id' ? Material::query() : Operation::query();
        $found = $query->whereIn('id', array_column($parsed, 'id'))->pluck('id')->all();

        if (count($found) !== count(array_unique(array_column($parsed, 'id')))) {
            throw ValidationException::withMessages([$field => __($notFoundMessage)]);
        }

        return $parsed;
    }

    /**
     * Unsaved lines of a draft for the recalculation, with the references
     * resolved so the calculator does not touch the database.
     *
     * @param  list<array{id: int, qty: float}>  $materials
     * @param  list<array{id: int, qty: float}>  $operations
     */
    protected function draftLines(int|string|null $productId, array $materials, array $operations): Collection
    {
        $materialById = Material::query()->whereIn('id', array_column($materials, 'id'))->get()->keyBy('id');
        $operationById = Operation::query()->whereIn('id', array_column($operations, 'id'))->get()->keyBy('id');

        $lines = new Collection;
        $position = 0;

        foreach ($materials as $row) {
            $lines->push((new ProductLine([
                'product_id' => $productId,
                'line_type' => ProductLine::TYPE_MATERIAL,
                'material_id' => $row['id'],
                'qty' => $row['qty'],
                'position' => $position++,
            ]))->setRelation('material', $materialById->get($row['id'])));
        }

        foreach ($operations as $row) {
            $lines->push((new ProductLine([
                'product_id' => $productId,
                'line_type' => ProductLine::TYPE_OPERATION,
                'operation_id' => $row['id'],
                'qty' => $row['qty'],
                'position' => $position++,
            ]))->setRelation('operation', $operationById->get($row['id'])));
        }

        return $lines;
    }

    /**
     * The composition is rebuilt in full on every save, the position follows
     * the order of the rows: materials first, then operations.
     *
     * @param  array<string, mixed>  $data
     */
    protected function syncLines(Product $product, array $data): void
    {
        $materials = $this->lineRows($data['materials'] ?? null, 'materials', 'material_id', 'Материал из состава не найден.');
        $operations = $this->lineRows($data['operations'] ?? null, 'operations', 'operation_id', 'Операция из состава не найдена.');

        $lines = [];
        $position = 0;

        foreach ($materials as $row) {
            $lines[] = ['line_type' => ProductLine::TYPE_MATERIAL, 'material_id' => $row['id'], 'qty' => $row['qty'], 'position' => $position++];
        }

        foreach ($operations as $row) {
            $lines[] = ['line_type' => ProductLine::TYPE_OPERATION, 'operation_id' => $row['id'], 'qty' => $row['qty'], 'position' => $position++];
        }

        $product->lines()->delete();
        $product->lines()->createMany($lines);
    }

    /**
     * @return array<string, mixed>
     */
    protected function validateProduct(Request $request, ?Tenant $tenant = null): array
    {
        $tenant ??= $this->requireTenant();

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'photo' => ['nullable', 'image', 'max:4096'],
            'markup_percent' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'price_mode' => ['nullable', Rule::in([Product::PRICE_MODE_AUTO, Product::PRICE_MODE_FIXED])],
            'fixed_price' => ['nullable', 'required_if:price_mode,'.Product::PRICE_MODE_FIXED, 'integer', 'min:0'],
            'materials' => ['nullable', 'array'],
            'materials.*.material_id' => ['required', 'integer', 'min:1'],
            'materials.*.qty' => ['required', 'numeric', 'gt:0'],
            'operations' => ['nullable', 'array'],
            'operations.*.operation_id' => ['required', 'integer', 'min:1'],
            'operations.*.qty' => ['required', 'numeric', 'gt:0'],
        ] + CustomFields::rules($tenant, CustomFieldDef::ENTITY_PRODUCT));
    }

    /**
     * Photo goes to the public disk (spec §4.2 photo_path); the previous file
     * is removed when replaced.
     */
    protected function storePhoto(Request $request, Product $product): void
    {
        $photo = $request->file('photo');

        if ($photo === null) {
            return;
        }

        if ($product->photo_path !== null) {
            Storage::disk('public')->delete($product->photo_path);
        }

        $product->update(['photo_path' => $photo->store('products', 'public')]);
    }

    /**
     * JSON payload after a mutation, or back to the screen with a flash message.
     */
    protected function saved(Request $request, Product $product, string $message, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['data' => $this->present($product->load(['lines.material', 'lines.operation']), $request->user())], $status);
        }

        return redirect()->route('products.index')->with('success', __($message, ['name' => $product->name]));
    }

    /**
     * @param  array{materials: int, operations: int, cost: int, price: int, profit: int, margin: float|null}  $calculation
     * @return array<string, mixed>
     */
    protected function presentCalculation(array $calculation, ?Authenticatable $user): array
    {
        $data = ['price' => $calculation['price']];

        if ($user?->fieldsCostVisible()) {
            $data += [
                'materials_cost' => $calculation['materials'],
                'operations_cost' => $calculation['operations'],
                'cost' => $calculation['cost'],
            ];
        }

        if ($user?->profitVisible()) {
            $data += ['profit' => $calculation['profit'], 'margin' => $calculation['margin']];
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(Product $product, ?Authenticatable $user): array
    {
        $calculation = $this->calculator->calculate($product);

        $data = [
            'id' => $product->id,
            'name' => $product->name,
            'description' => $product->description,
            'photo_url' => $product->photo_path === null ? null : Storage::disk('public')->url($product->photo_path),
            'price_mode' => $product->price_mode,
            'fixed_price' => $product->fixed_price,
            'markup_percent' => $product->markup_percent === null ? null : (float) $product->markup_percent,
            // The values of the custom fields of the record (spec §4.4).
            'custom_fields' => $product->custom_fields,
            'price' => $calculation['price'],
            'materials' => $product->lines
                ->where('line_type', ProductLine::TYPE_MATERIAL)
                ->map(fn (ProductLine $line) => $this->presentMaterialLine($line, $user))
                ->values()
                ->all(),
            'operations' => $product->lines
                ->where('line_type', ProductLine::TYPE_OPERATION)
                ->map(fn (ProductLine $line) => $this->presentOperationLine($line, $user))
                ->values()
                ->all(),
        ];

        if ($user?->fieldsCostVisible()) {
            $data += [
                'materials_cost' => $calculation['materials'],
                'operations_cost' => $calculation['operations'],
                'cost' => $calculation['cost'],
            ];
        }

        if ($user?->profitVisible()) {
            $data += ['profit' => $calculation['profit'], 'margin' => $calculation['margin']];
        }

        return $data;
    }

    /**
     * The prices of materials and operations are financial data (spec §6.3,
     * addendum №1 §1.7).
     *
     * @return array<string, mixed>
     */
    protected function presentMaterialLine(ProductLine $line, ?Authenticatable $user): array
    {
        $material = $line->material;

        $row = [
            'material_id' => $material?->id,
            'name' => $material?->name,
            'unit' => $material?->unit,
            'qty' => (float) $line->qty,
        ];

        if ($user?->fieldsCostVisible() && $material !== null) {
            $row['price'] = $material->price;
            $row['cost'] = $this->calculator->lineCost((float) $line->qty, $material->price);
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    protected function presentOperationLine(ProductLine $line, ?Authenticatable $user): array
    {
        $operation = $line->operation;

        $row = [
            'operation_id' => $operation?->id,
            'name' => $operation?->name,
            'unit' => $operation?->unit,
            'qty' => (float) $line->qty,
        ];

        if ($user?->fieldsCostVisible() && $operation !== null) {
            $row['price'] = $operation->price;
            $row['cost'] = $this->calculator->lineCost((float) $line->qty, $operation->price);
        }

        return $row;
    }
}
