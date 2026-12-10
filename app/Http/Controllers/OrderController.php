<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsOrders;
use App\Http\Controllers\Concerns\PresentsTasks;
use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Client;
use App\Models\CustomFieldDef;
use App\Models\DocumentTemplate;
use App\Models\Order;
use App\Models\OrderCostFact;
use App\Models\OrderStatus;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Task;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Support\CustomFields;
use App\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Orders of the workspace with configurable statuses (spec §4.3, §8.1).
 * JSON for the API, HTML for the screens (?status=<key>, ?due=overdue|date
 * filter the list). The list and the prices follow the orders.view scope:
 * executors see their own orders without money (criterion 11.5).
 */
class OrderController extends Controller
{
    use PresentsOrders, PresentsTasks, ResolvesWorkspace;

    public function __construct(
        protected TenantContext $context,
        protected OrderService $orders,
    ) {}

    /**
     * Orders with the status and due date filters. The route is not gated by
     * `can:` — the 'own' scope filters the list here, users without
     * orders.view are rejected.
     */
    public function index(Request $request): JsonResponse|View
    {
        $this->requireTenant();

        $user = $request->user();
        $scope = $user?->scopeFor('orders.view');

        abort_if($scope === null, 403);

        $query = Order::query()
            ->with(['status', 'client', 'items.product'])
            ->when($scope === Permission::SCOPE_OWN, fn (Builder $builder) => $builder->where('assignee_id', $user->id))
            ->when($request->filled('status'), fn (Builder $builder) => $builder
                ->whereHas('status', fn (Builder $builder) => $builder->where('key', $request->string('status'))))
            ->orderBy('number');

        if ($request->filled('due')) {
            $this->applyDueFilter($query, (string) $request->input('due'));
        }

        $orders = $query->get();

        if (! $request->wantsJson()) {
            return view('orders.index', $this->listView($request, $user, $orders));
        }

        return response()->json([
            'data' => $orders->map(fn (Order $order) => $this->presentOrder($order, $user))->all(),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $data = $this->validateOrder($request, $tenant);
        // The values of the custom fields go after the validated data (spec §4.4).
        $data['custom_fields'] = CustomFields::values($tenant, CustomFieldDef::ENTITY_ORDER, $request);

        $order = $this->orders->create($tenant, $request->user(), $data);

        return $this->saved($request, $order, 'Заказ :number создан.', 201);
    }

    public function show(Request $request, Order $order): JsonResponse|View
    {
        $this->requireTenant();

        $order = $order->load(['status', 'client', 'items.product', 'tasks.assignee']);

        if (! $request->wantsJson()) {
            return view('orders.show', $this->cardView($order, $request->user()));
        }

        return response()->json([
            'data' => $this->presentOrder($order, $request->user()),
        ]);
    }

    public function update(Request $request, Order $order): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $data = $request->validate([
            'prepayment' => ['nullable', 'integer', 'min:0'],
            'due_date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:5000'],
            'assignee_id' => ['nullable', Rule::exists('memberships', 'user_id')->where('tenant_id', $this->context->tenantId())],
        ]);

        $order = $this->orders->update($order, $data, $request->user());

        return $this->saved($request, $order, 'Заказ :number сохранён.', 200, route('orders.show', $order));
    }

    public function destroy(Request $request, Order $order): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $this->orders->delete($order, $request->user());

        if ($request->wantsJson()) {
            return response()->json(['data' => ['id' => $order->id, 'deleted' => true]]);
        }

        return redirect()->route('orders.index')->with('success', __('Заказ :number удалён.', ['number' => $order->number]));
    }

    /**
     * Status change (spec §5 rule 2): materials of the write-off trigger are
     * written off, warnings of shortages come back to the client.
     */
    public function changeStatus(Request $request, Order $order): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $data = $request->validate([
            'status_id' => ['required', Rule::exists('order_statuses', 'id')->where('tenant_id', $tenant->id)],
        ]);

        $status = OrderStatus::query()->findOrFail((int) $data['status_id']);

        $result = $this->orders->changeStatus($order, $status, $request->user());

        if ($request->wantsJson()) {
            return response()->json([
                'data' => $this->presentOrder($result['order']->load(['status', 'items.product']), $request->user()),
                'warnings' => $result['warnings'],
            ]);
        }

        return redirect()->route('orders.show', $order)
            ->with('success', __('Статус заказа :number изменён.', ['number' => $order->number]))
            ->with('warnings', $result['warnings']);
    }

    /**
     * Rebuild the plan of the positions by the current prices (addendum №1
     * §2.3): allowed only until the write-off, 422 after it.
     */
    public function recalcPlan(Request $request, Order $order): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $order = $this->orders->recalcPlan($order, $request->user());

        if ($request->wantsJson()) {
            return response()->json([
                'data' => $this->presentOrder($order->load(['status', 'items.product']), $request->user()),
            ]);
        }

        return redirect()->route('orders.show', $order)
            ->with('success', __('План заказа :number пересчитан по текущим ценам.', ['number' => $order->number]));
    }

    /**
     * A manual correction of a fact row (addendum №1 §2.3, right
     * `orders.edit_fact`): the quantity and optionally the unit price; the
     * amount follows and the correction is audited.
     */
    public function updateFact(Request $request, Order $order, OrderCostFact $fact): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        // The fact of another order (or workspace) is not reachable through this route.
        abort_if($fact->order_id !== $order->id, 404);

        $data = $request->validate([
            'qty' => ['required', 'numeric', 'gt:0', 'max:999999.999'],
            'unit_price' => ['nullable', 'integer', 'min:0'],
        ]);

        $fact = $this->orders->updateFact($order, $fact, $data, $request->user());

        if ($request->wantsJson()) {
            return response()->json(['data' => $this->presentFact($fact)]);
        }

        return redirect()->route('orders.show', $order)
            ->with('success', __('Факт заказа :number сохранён.', ['number' => $order->number]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function presentFact(OrderCostFact $fact): array
    {
        return [
            'id' => $fact->id,
            'order_item_id' => $fact->order_item_id,
            'line_type' => $fact->line_type,
            'ref_id' => $fact->ref_id,
            'name' => $fact->name,
            'unit' => $fact->unit,
            'qty' => (float) $fact->qty,
            'unit_price' => (int) $fact->unit_price,
            'amount' => (int) $fact->amount,
            'source' => $fact->source,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function validateOrder(Request $request, Tenant $tenant): array
    {
        return $request->validate([
            // A client is mandatory in the creation form (spec §8.1); the column
            // stays nullable (spec §4.3) for orders without a client later on.
            'client_id' => ['required', Rule::exists('clients', 'id')->where('tenant_id', $tenant->id)],
            // The asset of service (spec §4.3): the car of an auto repair shop.
            'asset_id' => ['nullable', Rule::exists('assets', 'id')->where('tenant_id', $tenant->id)],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $tenant->id)],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999.999'],
            'prepayment' => ['nullable', 'integer', 'min:0'],
            'due_date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:5000'],
            'assignee_id' => ['nullable', Rule::exists('memberships', 'user_id')->where('tenant_id', $tenant->id)],
        ] + CustomFields::rules($tenant, CustomFieldDef::ENTITY_ORDER));
    }

    /**
     * The due filter: «overdue» — past due orders, otherwise a date and
     * everything due up to it.
     */
    protected function applyDueFilter(Builder $query, string $due): void
    {
        if ($due === 'overdue') {
            $query->whereDate('due_date', '<', now()->toDateString());

            return;
        }

        if (! is_string($due) || strtotime($due) === false) {
            throw ValidationException::withMessages([
                'due' => __('Укажите дату или слово «overdue».'),
            ]);
        }

        $query->whereDate('due_date', '<=', $due);
    }

    /**
     * JSON payload after a mutation, or back to the screen with a flash message.
     */
    protected function saved(Request $request, Order $order, string $message, int $status = 200, ?string $redirect = null): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json([
                'data' => $this->presentOrder($order->load(['status', 'items.product']), $request->user()),
            ], $status);
        }

        return redirect()->to($redirect ?? route('orders.index'))
            ->with('success', __($message, ['number' => $order->number]));
    }

    /**
     * Data of the list screen: the presented orders, the indicators on top
     * (spec §8.1) and the dictionaries of the creation form.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<string, mixed>
     */
    protected function listView(Request $request, ?Authenticatable $user, Collection $orders): array
    {
        $canPrices = $this->seesOrderPrices($user);

        return [
            'orders' => $orders->map(fn (Order $order) => $this->presentOrder($order, $user))->all(),
            'metrics' => $this->metrics($orders, $canPrices),
            'statuses' => $this->requireTenant()->orderStatuses()->orderBy('position')->get(),
            'clients' => Client::query()->orderBy('name')->get(),
            'products' => Product::query()->orderBy('name')->get(),
            // The objects of service for the creation form (spec §4.3): they are
            // shown only when the workspace has them (an auto repair shop).
            'assets' => $this->requireTenant()->assets()->with('client')->orderBy('title')->get(),
            // The custom fields of the order (spec §4.4).
            'orderFieldDefs' => CustomFields::defs($this->requireTenant(), CustomFieldDef::ENTITY_ORDER),
            'canCreate' => (bool) $user?->can('orders.create'),
            'canPrices' => $canPrices,
            'statusFilter' => (string) $request->input('status', ''),
            'dueFilter' => (string) $request->input('due', ''),
        ];
    }

    /**
     * Data of the order card: the presented order, its tasks and the rights
     * of the user over the blocks of the card.
     *
     * @return array<string, mixed>
     */
    protected function cardView(Order $order, ?Authenticatable $user): array
    {
        $hasFact = $this->orders->hasFact($order);

        return [
            'order' => $this->presentOrder($order, $user),
            'clientName' => $order->client?->name,
            // The object of service of the card (spec §4.3): «Автомобиль: Toyota Camry».
            'assetTitle' => $order->asset?->title,
            'tasks' => $order->tasks->map(fn (Task $task) => $this->presentTask($task))->all(),
            'statuses' => $order->tenant->orderStatuses()->orderBy('position')->get(),
            'canEdit' => (bool) $user?->can('orders.edit', $order),
            'canDelete' => (bool) $user?->can('orders.delete'),
            'canChangeStatus' => (bool) $user?->can('orders.change_status', $order),
            'canAssign' => (bool) $user?->can('tasks.assign'),
            'scopeTake' => $user?->scopeFor('tasks.take'),
            'scopeComplete' => $user?->scopeFor('tasks.complete'),
            'canPrices' => $this->seesOrderPrices($user),
            // The cost block and the warning of the current margin follow the
            // finance rights (addendum №1 §2.3, §2.5).
            'canCost' => (bool) $user?->fieldsCostVisible(),
            'canProfit' => (bool) $user?->profitVisible(),
            'currentMarginLow' => $user?->profitVisible() && ! $hasFact && $this->orders->isCurrentMarginLow($order),
            // The plan is recalculable only until the write-off (spec §5 rule 1).
            'canRecalcPlan' => (bool) $user?->can('orders.edit', $order) && ! $hasFact,
            'userId' => $user?->getAuthIdentifier(),
            // The block «Документы» of the card (spec §8.1, §8.5): generated
            // documents (the act of the «Отгружен» trigger lands here too) and
            // the templates for the generation form.
            'documents' => $order->documents()->with('template')->orderBy('id')->get(),
            'documentTemplates' => $this->requireTenant()->documentTemplates()->orderBy('type')->orderBy('name')->get(),
            'documentTypes' => DocumentTemplate::TYPE_LABELS,
            'canGenerate' => (bool) $user?->can('documents.generate'),
            // The preview, the PDF and the marks follow documents.view: without
            // it the links are not rendered at all (a storekeeper sees orders
            // but not the documents).
            'canViewDocuments' => $user?->scopeFor('documents.view') !== null,
        ];
    }

    /**
     * Indicators on top of the list (spec §8.1): «в работе» — orders of the
     * non-final statuses except the ready one, «к отгрузке» — ready ones,
     * «к получению» — the money due of the unfinished orders (the prototype
     * of §8.1); overdue ones are counted separately. The scope of the user
     * is already applied to $orders.
     *
     * @param  Collection<int, Order>  $orders
     * @return array{in_work: int, to_ship: int, to_receive: int, overdue: int}
     */
    protected function metrics(Collection $orders, bool $withMoney): array
    {
        $today = now()->toDateString();
        $metrics = ['in_work' => 0, 'to_ship' => 0, 'to_receive' => 0, 'overdue' => 0];

        foreach ($orders as $order) {
            $final = (bool) $order->status?->is_final;

            if (! $final) {
                $order->status !== null && $order->status->key === 'ready'
                    ? $metrics['to_ship']++
                    : $metrics['in_work']++;

                if ($withMoney) {
                    $metrics['to_receive'] += $this->orders->balanceDue($order);
                }
            }

            if ($order->due_date !== null && $order->due_date->toDateString() < $today) {
                $metrics['overdue']++;
            }
        }

        return $metrics;
    }
}
