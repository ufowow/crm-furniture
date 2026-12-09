<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsMaterials;
use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Material;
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
        $this->requireTenant();

        $attributes = $this->attributes($request, forCreation: true);

        // The balance starts at zero and is filled by the movement below,
        // so an initial quantity is not counted twice.
        $material = Material::create(['stock_qty' => 0] + $attributes);

        // An initial balance is recorded as a purchase movement, so the history stays complete.
        if ($attributes['stock_qty'] > 0) {
            $this->stock->receive($material, $attributes['stock_qty'], $request->user()?->id);
        }

        return $this->saved($request, $material, 'Материал «:name» создан.', 201);
    }

    public function update(Request $request, Material $material): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $material->update($this->attributes($request, forCreation: false));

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
