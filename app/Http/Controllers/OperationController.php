<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Operation;
use App\Models\PriceChange;
use App\Services\PriceChangeService;
use App\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Operations of the workspace (spec §4.2, addendum №1 §1): the reference used
 * by the product composition. JSON for the API; HTML shows the operations
 * screen, where the nomenclature is maintained. The price is financial data
 * (addendum №1 §1.7): it is omitted from the response without finance.view_cost
 * or products.view_cost (spec §6.3).
 */
class OperationController extends Controller
{
    use ResolvesWorkspace;

    public function __construct(
        protected TenantContext $context,
        protected PriceChangeService $priceChanges,
    ) {}

    public function index(Request $request): JsonResponse|View
    {
        $this->requireTenant();

        $operations = Operation::query()->orderBy('name')->get();

        if ($request->wantsJson()) {
            return response()->json([
                'data' => $operations->map(fn (Operation $operation) => $this->present($operation, $request->user()))->all(),
            ]);
        }

        $editId = $request->integer('edit');

        return view('operations.index', [
            'operations' => $operations,
            // $editing — операция, открытая через ?edit=ID. После ошибки валидации
            // панель создания снова открыта, чтобы были видны ошибки и старый ввод.
            'editing' => $editId > 0 ? $operations->firstWhere('id', $editId) : null,
            'canEdit' => (bool) $request->user()?->can('operations.edit'),
            'canSeeCost' => (bool) $request->user()?->fieldsCostVisible(),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $operation = Operation::create($this->attributes($request));

        return $this->saved($request, $operation, 'Операция «:name» создана.', 201);
    }

    public function update(Request $request, Operation $operation): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $attributes = $this->attributes($request);
        $oldPrice = (int) $operation->price;

        $operation->update($attributes);

        // A manual price change goes to the journal (spec §5 rule 7, rule 9);
        // saving the same value is not an event.
        $this->priceChanges->record($operation, $oldPrice, (int) $attributes['price'], PriceChange::SOURCE_MANUAL, $request->user()?->id);

        return $this->saved($request, $operation, 'Операция «:name» сохранена.');
    }

    /**
     * The system operation «Работа» cannot be deleted: the hours of work of
     * the tech cards refer to it (addendum №1 §1.4).
     */
    public function destroy(Request $request, Operation $operation): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        if ($operation->is_system) {
            throw ValidationException::withMessages([
                'operation' => __('Системную операцию «Работа» удалить нельзя.'),
            ]);
        }

        $operation->delete();

        if ($request->wantsJson()) {
            return response()->json(['data' => ['id' => $operation->id, 'deleted' => true]]);
        }

        return redirect()->route('operations.index')->with('success', __('Операция «:name» удалена.', ['name' => $operation->name]));
    }

    /**
     * The price is entered in rubles and arrives as kopecks (spec §4), like on
     * the stock screen.
     *
     * @return array<string, int|string|null>
     */
    protected function attributes(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'unit' => ['required', 'string', 'max:255'],
            'price' => ['required', 'integer', 'min:0'],
            'kind' => ['nullable', Rule::in([Operation::KIND_INTERNAL, Operation::KIND_EXTERNAL])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return [
            'name' => $data['name'],
            'unit' => $data['unit'],
            'price' => (int) $data['price'],
            'kind' => $data['kind'] ?? Operation::KIND_INTERNAL,
            'note' => $data['note'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(Operation $operation, ?Authenticatable $user): array
    {
        $data = [
            'id' => $operation->id,
            'name' => $operation->name,
            'unit' => $operation->unit,
            'kind' => $operation->kind,
            'note' => $operation->note,
            'is_active' => $operation->is_active,
            'is_system' => $operation->is_system,
        ];

        if ($user?->fieldsCostVisible()) {
            $data['price'] = $operation->price;
        }

        return $data;
    }

    /**
     * JSON payload after a mutation, or back to the screen with a flash message.
     */
    protected function saved(Request $request, Operation $operation, string $message, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['data' => $this->present($operation, $request->user())], $status);
        }

        return redirect()->route('operations.index')->with('success', __($message, ['name' => $operation->name]));
    }
}
