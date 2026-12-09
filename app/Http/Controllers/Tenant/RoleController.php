<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Services\RoleService;
use App\Support\PermissionCatalog;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RoleController extends Controller
{
    public function __construct(
        protected TenantContext $context,
        protected RoleService $roles,
    ) {}

    /**
     * Roles of the workspace with their permissions, plus the permission catalog.
     * HTML for the screen (?edit=ID opens the editor), JSON for the API.
     */
    public function index(Request $request): JsonResponse|View
    {
        $tenant = $this->requireTenant();

        $roles = $tenant->roles()->with('rolePermissions')->orderBy('id')->get();

        if ($request->wantsJson()) {
            return response()->json([
                'data' => $roles->map(fn (Role $role) => $this->present($role))->all(),
                'permissions' => PermissionCatalog::definitions(),
                'modules' => PermissionCatalog::modules(),
            ]);
        }

        $editing = $this->editingRole($request, $roles);
        $canManage = (bool) $request->user()?->can('roles.manage');

        return view('roles.index', [
            'roles' => $roles,
            'editing' => $editing,
            'canManage' => $canManage,
            'createMode' => $canManage && $editing === null && $request->boolean('create'),
            'definitions' => PermissionCatalog::definitions(),
            'modules' => PermissionCatalog::modules(),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $data = $this->validateRole($request);

        $role = $this->roles->create($tenant, $data['name'], $data['permissions']);

        return $this->saved($request, $role, 'Роль «:name» создана.', 201);
    }

    /**
     * Copy a system preset (or any role): the copy is editable (spec §6.5).
     */
    public function copy(Request $request, Role $role): JsonResponse|RedirectResponse
    {
        $this->requireTenantRole($role);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $copy = $this->roles->copy($role, $data['name']);

        return $this->saved($request, $copy, 'Создана копия роли «:name».', 201);
    }

    public function update(Request $request, Role $role): JsonResponse|RedirectResponse
    {
        $this->requireTenantRole($role);
        $this->authorize('update', $role);

        $data = $this->validateRole($request, $role);

        $role = $this->roles->update($role, $data['name'], $data['permissions']);

        return $this->saved($request, $role, 'Роль «:name» сохранена.');
    }

    public function destroy(Request $request, Role $role): JsonResponse|RedirectResponse
    {
        $this->requireTenantRole($role);
        $this->authorize('delete', $role);

        $this->roles->delete($role);

        if ($request->wantsJson()) {
            return response()->json(['data' => ['id' => $role->id, 'deleted' => true]]);
        }

        return redirect()->route('roles.index')->with('success', __('Роль «:name» удалена.', ['name' => $role->name]));
    }

    /**
     * @return array{name: string, permissions: array<string, string>}
     */
    protected function validateRole(Request $request, ?Role $role = null): array
    {
        $this->mergeFormPermissions($request);

        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('roles', 'name')
                    ->where('tenant_id', $this->context->tenantId())
                    ->withoutTrashed()
                    ->ignore($role?->id),
            ],
            'permissions' => ['present', 'array'],
        ]);

        $permissions = [];

        foreach ($data['permissions'] as $code => $scope) {
            $code = (string) $code;

            if (! PermissionCatalog::exists($code)) {
                throw ValidationException::withMessages(["permissions.{$code}" => __('Неизвестное право.')]);
            }

            if ($scope === null || $scope === '') {
                continue;
            }

            if (! in_array($scope, [Permission::SCOPE_ALL, Permission::SCOPE_OWN], true)) {
                throw ValidationException::withMessages(["permissions.{$code}" => __('Область должна быть «все» или «только свои».')]);
            }

            if ($scope === Permission::SCOPE_OWN && ! PermissionCatalog::supportsOwnScope($code)) {
                throw ValidationException::withMessages(["permissions.{$code}" => __('Для этого права область «только свои» недоступна.')]);
            }

            $permissions[$code] = $scope;
        }

        return ['name' => $data['name'], 'permissions' => $permissions];
    }

    /**
     * The Blade form sends enabled permission checkboxes (`granted[code]`) together
     * with scope radios (`permissions[code]`); merge them into the API shape
     * (code => 'all'|'own'). JSON requests without `granted` are left untouched.
     */
    protected function mergeFormPermissions(Request $request): void
    {
        $granted = $request->input('granted');

        if (! is_array($granted)) {
            return;
        }

        $scopes = $request->input('permissions');
        $permissions = [];

        foreach (array_keys($granted) as $code) {
            $permissions[$code] = is_array($scopes) && ($scopes[$code] ?? null) === Permission::SCOPE_OWN
                ? Permission::SCOPE_OWN
                : Permission::SCOPE_ALL;
        }

        $request->merge(['permissions' => $permissions]);
    }

    /**
     * Role opened in the editor via ?edit=ID (null when the screen shows only the list).
     */
    protected function editingRole(Request $request, Collection $roles): ?Role
    {
        $id = $request->integer('edit');

        return $id > 0 ? $roles->firstWhere('id', $id) : null;
    }

    /**
     * JSON payload after a mutation, or back to the screen with a flash message.
     */
    protected function saved(Request $request, Role $role, string $message, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['data' => $this->present($role)], $status);
        }

        return redirect()
            ->route('roles.index')
            ->with('success', __($message, ['name' => $role->name]));
    }

    protected function requireTenant(): Tenant
    {
        $tenant = $this->context->tenant();

        abort_if($tenant === null, 403, 'Мастерская не выбрана.');

        return $tenant;
    }

    protected function requireTenantRole(Role $role): void
    {
        $this->requireTenant();

        abort_unless($role->tenant_id === $this->context->tenantId(), 404);
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(Role $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'is_system' => $role->is_system,
            'is_owner' => $role->is_owner,
            'based_on_preset' => $role->based_on_preset,
            'permissions' => $role->permissions(),
        ];
    }
}
