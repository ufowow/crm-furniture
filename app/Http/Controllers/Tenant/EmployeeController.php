<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Role;
use App\Services\RoleService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EmployeeController extends Controller
{
    public function __construct(
        protected TenantContext $context,
        protected RoleService $roles,
    ) {}

    /**
     * Members of the workspace with their roles. HTML for the screen, JSON for the API.
     */
    public function index(Request $request): JsonResponse|View
    {
        $tenant = $this->context->tenant();

        abort_if($tenant === null, 403, 'Мастерская не выбрана.');

        $memberships = Membership::query()
            ->where('tenant_id', $tenant->id)
            ->with(['user:id,name,email,phone', 'role.rolePermissions'])
            ->orderBy('id')
            ->get();

        if ($request->wantsJson()) {
            return response()->json([
                'data' => $memberships->map(fn (Membership $membership) => $this->present($membership))->all(),
            ]);
        }

        return view('employees.index', [
            'memberships' => $memberships,
            'roles' => $tenant->roles()->with('rolePermissions')->orderBy('id')->get(),
        ]);
    }

    /**
     * Assign a role to a member (spec §6.5, criterion 11.6).
     */
    public function update(Request $request, Membership $membership): JsonResponse|RedirectResponse
    {
        $tenant = $this->context->tenant();

        abort_if($tenant === null, 403, 'Мастерская не выбрана.');
        abort_unless($membership->tenant_id === $tenant->id, 404);

        $data = $request->validate([
            'role_id' => [
                'nullable',
                Rule::exists('roles', 'id')->where('tenant_id', $tenant->id)->withoutTrashed(),
            ],
        ]);

        $role = $data['role_id'] !== null ? Role::query()->findOrFail($data['role_id']) : null;

        $membership = $this->roles->assignToMembership($membership, $role);

        if ($request->wantsJson()) {
            return response()->json(['data' => $this->present($membership)]);
        }

        return redirect()
            ->route('employees.index')
            ->with('success', $role
                ? __('Роль «:name» назначена.', ['name' => $role->name])
                : __('Роль сотрудника снята.'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(Membership $membership): array
    {
        return [
            'id' => $membership->id,
            'status' => $membership->status,
            'user' => $membership->user ? [
                'id' => $membership->user->id,
                'name' => $membership->user->name,
                'email' => $membership->user->email,
                'phone' => $membership->user->phone,
            ] : null,
            'role' => $membership->role ? [
                'id' => $membership->role->id,
                'name' => $membership->role->name,
                'is_system' => $membership->role->is_system,
                'is_owner' => $membership->role->is_owner,
            ] : null,
        ];
    }
}
