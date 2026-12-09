<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductMaterial;
use App\Services\CostCalculator;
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
 * Products and services with their tech card (spec §4.2) and the cost
 * calculation (spec §5). Cost fields of the JSON are returned only with the
 * matching rights (spec §6.3).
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

        $products = Product::query()->with('materials')->orderBy('name')->get();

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
        $this->requireTenant();

        $data = $this->validateProduct($request);

        $product = Product::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'labor_hours' => (float) ($data['labor_hours'] ?? 0),
            'markup_percent' => isset($data['markup_percent']) ? (float) $data['markup_percent'] : null,
        ]);

        $this->storePhoto($request, $product);
        $product->materials()->sync($this->composition($data['materials'] ?? null));

        return $this->saved($request, $product, 'Изделие «:name» создано.', 201);
    }

    public function update(Request $request, Product $product): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $data = $this->validateProduct($request);

        $product->update([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'labor_hours' => (float) ($data['labor_hours'] ?? 0),
            'markup_percent' => isset($data['markup_percent']) ? (float) $data['markup_percent'] : null,
        ]);

        $this->storePhoto($request, $product);
        $product->materials()->sync($this->composition($data['materials'] ?? null));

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
     * (`product_id`) or a draft (`labor_hours` + `materials`).
     */
    public function calculate(Request $request): JsonResponse
    {
        $tenant = $this->requireTenant();

        $data = $request->validate([
            'product_id' => ['nullable', Rule::exists('products', 'id')->where('tenant_id', $tenant->id)],
            'markup' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'labor_hours' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'materials' => ['nullable', 'array'],
            'materials.*.material_id' => ['required', 'integer', 'min:1'],
            'materials.*.qty' => ['required', 'numeric', 'gt:0'],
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
            ? Product::query()->with('materials')->findOrFail((int) $data['product_id'])
            : new Product(['name' => '', 'labor_hours' => 0, 'markup_percent' => null]);

        if (isset($data['labor_hours'])) {
            $product->labor_hours = $data['labor_hours'];
        }

        $composition = $this->composition($data['materials'] ?? null);

        if ($composition !== []) {
            $product->setRelation('materials', $this->materialsFor($composition, $product->id));
        }

        return $product;
    }

    /**
     * Composition rows of the request as [material_id => ['qty' => ...]];
     * every material must belong to the workspace.
     *
     * @return array<int, array<string, float>>
     */
    protected function composition(mixed $rows): array
    {
        if (! is_array($rows) || $rows === []) {
            return [];
        }

        $qtyById = [];

        foreach ($rows as $row) {
            $materialId = (int) ($row['material_id'] ?? 0);
            $qty = (float) ($row['qty'] ?? 0);

            if ($materialId < 1 || $qty <= 0) {
                throw ValidationException::withMessages([
                    'materials' => __('Укажите материал и его количество.'),
                ]);
            }

            $qtyById[$materialId] = $qty;
        }

        $found = Material::query()->whereIn('id', array_keys($qtyById))->pluck('id')->all();

        if (count($found) !== count($qtyById)) {
            throw ValidationException::withMessages([
                'materials' => __('Материал из состава не найден.'),
            ]);
        }

        return array_map(fn (float $qty) => ['qty' => $qty], $qtyById);
    }

    /**
     * @param  array<int, array<string, float>>  $composition
     */
    protected function materialsFor(array $composition, ?int $productId): Collection
    {
        return Material::query()->whereIn('id', array_keys($composition))->get()
            ->map(fn (Material $material) => $material->setRelation('pivot', new ProductMaterial([
                'product_id' => $productId,
                'material_id' => $material->id,
                'qty' => $composition[$material->id]['qty'],
            ])));
    }

    /**
     * @return array<string, mixed>
     */
    protected function validateProduct(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'photo' => ['nullable', 'image', 'max:4096'],
            'labor_hours' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'markup_percent' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'materials' => ['nullable', 'array'],
            'materials.*.material_id' => ['required', 'integer', 'min:1'],
            'materials.*.qty' => ['required', 'numeric', 'gt:0'],
        ]);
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
            return response()->json(['data' => $this->present($product->load('materials'), $request->user())], $status);
        }

        return redirect()->route('products.index')->with('success', __($message, ['name' => $product->name]));
    }

    /**
     * @param  array{materials: int, labor: int, cost: int, price: int, profit: int, margin: float|null}  $calculation
     * @return array<string, mixed>
     */
    protected function presentCalculation(array $calculation, ?Authenticatable $user): array
    {
        $data = ['price' => $calculation['price']];

        if ($user?->fieldsCostVisible()) {
            $data += ['materials' => $calculation['materials'], 'labor' => $calculation['labor'], 'cost' => $calculation['cost']];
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
            'labor_hours' => (float) $product->labor_hours,
            'markup_percent' => $product->markup_percent === null ? null : (float) $product->markup_percent,
            'price' => $calculation['price'],
            'composition' => $product->materials
                ->map(fn (Material $material) => $this->presentCompositionRow($material, $user))
                ->all(),
        ];

        if ($user?->fieldsCostVisible()) {
            $data += ['materials' => $calculation['materials'], 'labor' => $calculation['labor'], 'cost' => $calculation['cost']];
        }

        if ($user?->profitVisible()) {
            $data += ['profit' => $calculation['profit'], 'margin' => $calculation['margin']];
        }

        return $data;
    }

    /**
     * Purchase price of a material is financial data (spec §6.3).
     *
     * @return array<string, mixed>
     */
    protected function presentCompositionRow(Material $material, ?Authenticatable $user): array
    {
        $row = [
            'material_id' => $material->id,
            'name' => $material->name,
            'unit' => $material->unit,
            'qty' => (float) $material->pivot->qty,
        ];

        if ($user?->fieldsCostVisible()) {
            $row['price'] = $material->price;
            $row['cost'] = $this->calculator->lineCost((float) $material->pivot->qty, $material->price);
        }

        return $row;
    }
}
