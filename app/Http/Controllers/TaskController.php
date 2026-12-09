<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsTasks;
use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Tasks of executors (spec §8.1): the list by the tasks.view scope, take and
 * complete for executors, assignment for managers (§6.3).
 */
class TaskController extends Controller
{
    use PresentsTasks, ResolvesWorkspace;

    public function __construct(
        protected TenantContext $context,
        protected TaskService $tasks,
    ) {}

    /**
     * Tasks of the user; with the 'all' scope — all tasks of the workspace.
     * The route is not gated by `can:` — the 'own' scope filters the list
     * here, users without tasks.view are rejected.
     */
    public function index(Request $request): JsonResponse|View
    {
        $this->requireTenant();

        $user = $request->user();
        $scope = $user?->scopeFor('tasks.view');

        abort_if($scope === null, 403);

        $tasks = Task::query()
            ->with(['order', 'assignee'])
            ->when($scope === Permission::SCOPE_OWN, fn (Builder $query) => $query->where('assignee_id', $user->id))
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->string('status')))
            ->orderBy('id')
            ->get();

        if (! $request->wantsJson()) {
            return view('tasks.index', [
                'tasks' => $tasks->map(fn (Task $task) => $this->presentTask($task))->all(),
                'userId' => $user?->getAuthIdentifier(),
                // The scopes of the buttons: taking covers the free tasks without
                // an assignee even with the own scope (see authorizeTake).
                'scopeTake' => $user?->scopeFor('tasks.take'),
                'scopeComplete' => $user?->scopeFor('tasks.complete'),
            ]);
        }

        return response()->json([
            'data' => $tasks->map(fn (Task $task) => $this->presentTask($task))->all(),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $data = $request->validate([
            'order_id' => ['required', Rule::exists('orders', 'id')->where('tenant_id', $tenant->id)],
            'title' => ['required', 'string', 'max:255'],
            'assignee_id' => ['nullable', Rule::exists('memberships', 'user_id')->where('tenant_id', $tenant->id)],
        ]);

        $assignee = isset($data['assignee_id'])
            ? User::query()->findOrFail((int) $data['assignee_id'])
            : null;

        $order = Order::query()->findOrFail((int) $data['order_id']);

        $task = $this->tasks->create($order, $data['title'], $assignee, $request->user());

        return $this->saved($request, $task, 'Задание создано.', 201);
    }

    public function take(Request $request, Task $task): JsonResponse|RedirectResponse
    {
        $this->requireTenant();
        $this->authorizeTake($request, $task);

        $task = $this->tasks->take($task, $request->user());

        return $this->saved($request, $task, 'Задание взято в работу.');
    }

    public function complete(Request $request, Task $task): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $task = $this->tasks->complete($task, $request->user());

        return $this->saved($request, $task, 'Задание завершено.');
    }

    public function assign(Request $request, Task $task): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $data = $request->validate([
            'user_id' => ['required', Rule::exists('memberships', 'user_id')->where('tenant_id', $tenant->id)],
        ]);

        $assignee = User::query()->findOrFail((int) $data['user_id']);

        $task = $this->tasks->assign($task, $assignee, $request->user());

        return $this->saved($request, $task, 'Исполнитель назначен.');
    }

    /**
     * Taking a free task is allowed with the 'own' scope too: the task has no
     * assignee yet and becomes the work of the taker (spec §8.1). The Gate
     * cannot express this for a record without an assignee, so the free case
     * is added here.
     */
    protected function authorizeTake(Request $request, Task $task): void
    {
        $user = $request->user();

        $allowed = $user?->can('tasks.take', $task)
            || ($task->assignee_id === null && $user?->scopeFor('tasks.take') === Permission::SCOPE_OWN);

        abort_if(! $allowed, 403);
    }

    /**
     * JSON payload after a mutation, or back to the screen with a flash message.
     */
    protected function saved(Request $request, Task $task, string $message, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['data' => $this->presentTask($task)], $status);
        }

        return redirect()->route('tasks.index')->with('success', __($message));
    }
}
