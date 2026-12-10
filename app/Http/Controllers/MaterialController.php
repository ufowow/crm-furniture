<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsMaterials;
use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Material;
use App\Models\PriceChange;
use App\Services\ImportService;
use App\Services\MaterialService;
use App\Services\PriceChangeService;
use App\Services\StockService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Materials of the workspace (spec §4.2). JSON for the API; HTML shows the
 * stock screen (§8.3), where the nomenclature is maintained.
 */
class MaterialController extends Controller
{
    use PresentsMaterials, ResolvesWorkspace;

    public function __construct(
        protected TenantContext $context,
        protected StockService $stock,
        protected PriceChangeService $priceChanges,
        protected MaterialService $materials,
    ) {}

    /**
     * Materials with the computed is_low (spec §5 rule 3). The purchase price
     * is a financial field: it is omitted from the response without
     * finance.view_cost or products.view_cost (spec §6.3).
     */
    public function index(Request $request): JsonResponse|View
    {
        $tenant = $this->requireTenant();

        $materials = Material::query()->orderBy('name')->get();

        if ($request->wantsJson()) {
            return response()->json([
                'data' => $materials->map(fn (Material $material) => $this->presentMaterial($material, $request->user()))->all(),
            ]);
        }

        $editId = $request->integer('edit');

        return view('stock.index', [
            'materials' => $materials,
            'low' => $this->stock->lowMaterials($tenant),
            'editing' => $editId > 0 ? $materials->firstWhere('id', $editId) : null,
            'canEdit' => (bool) $request->user()?->can('stock.edit'),
            'canReceive' => (bool) $request->user()?->can('stock.receive'),
            'canSeeCost' => (bool) $request->user()?->fieldsCostVisible(),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $material = $this->materials->create($tenant, $this->attributes($request, forCreation: true), $request->user()?->id);

        return $this->saved($request, $material, 'Материал «:name» создан.', 201);
    }

    /**
     * Nomenclature import from Excel/CSV (spec §9, criterion 11.2): valid
     * rows become materials, the errors are collected row by row and do not
     * stop the import. The right of the screen — stock.edit (DECISIONS):
     * the import creates the same records as the editor.
     */
    public function import(Request $request, ImportService $imports): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $validated = $request->validate(['file' => ['required', 'file', 'max:4096']]);

        $result = $imports->importMaterials($tenant, $validated['file'], $request->user());

        if ($request->wantsJson()) {
            return response()->json(['data' => $result]);
        }

        return redirect()->route('materials.index')->with('import', $result);
    }

    public function update(Request $request, Material $material): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $attributes = $this->attributes($request, forCreation: false);
        $oldPrice = (int) $material->price;

        $material->update($attributes);

        // A manual price change goes to the journal (spec §5 rule 7, rule 9);
        // saving the same value is not an event.
        $this->priceChanges->record($material, $oldPrice, (int) $attributes['price'], PriceChange::SOURCE_MANUAL, $request->user()?->id);

        return $this->saved($request, $material, 'Материал «:name» сохранён.');
    }

    public function destroy(Request $request, Material $material): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $material->delete();

        if ($request->wantsJson()) {
            return response()->json(['data' => ['id' => $material->id, 'deleted' => true]]);
        }

        return redirect()->route('materials.index')->with('success', __('Материал «:name» удалён.', ['name' => $material->name]));
    }

    /**
     * Stock quantity is editable only on creation; afterwards it changes
     * exclusively through stock movements (see StockController).
     *
     * @return array<string, float|int|string|null>
     */
    protected function attributes(Request $request, bool $forCreation): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'unit' => ['required', 'string', 'max:255'],
            'price' => ['required', 'integer', 'min:0'],
            'min_stock_qty' => ['nullable', 'numeric', 'min:0'],
            'lot_size' => ['nullable', 'numeric', 'min:0'],
        ];

        if ($forCreation) {
            $rules['stock_qty'] = ['nullable', 'numeric', 'min:0'];
        }

        $data = $request->validate($rules);

        $attributes = [
            'name' => $data['name'],
            'unit' => $data['unit'],
            'price' => (int) $data['price'],
            'min_stock_qty' => (float) ($data['min_stock_qty'] ?? 0),
            'lot_size' => isset($data['lot_size']) ? (float) $data['lot_size'] : null,
        ];

        if ($forCreation) {
            $attributes['stock_qty'] = (float) ($data['stock_qty'] ?? 0);
        }

        return $attributes;
    }

    /**
     * JSON payload after a mutation, or back to the screen with a flash message.
     */
    protected function saved(Request $request, Material $material, string $message, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['data' => $this->presentMaterial($material, $request->user())], $status);
        }

        return redirect()->route('materials.index')->with('success', __($message, ['name' => $material->name]));
    }
}
