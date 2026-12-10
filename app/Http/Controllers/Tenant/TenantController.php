<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Tenant;
use App\Services\IndustryPresetService;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TenantController extends Controller
{
    public function __construct(protected TenantContext $context) {}

    /**
     * Display the workspace creation form.
     */
    public function create(): View
    {
        return view('tenants.create');
    }

    /**
     * Store a new workspace configured by the industry preset (spec §7):
     * role presets, order statuses, document templates, terminology, custom
     * fields, calculation settings, the system operation «Работа» and the
     * sample nomenclature. Without a preset the legacy defaults apply.
     */
    public function store(Request $request, IndustryPresetService $presets): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'industry_preset' => ['nullable', 'in:'.implode(',', array_keys(Tenant::INDUSTRY_PRESETS))],
        ]);

        // The tariff of the new workspace (spec §10): the default key of the
        // config of tariffs — «Старт».
        $tenant = Tenant::create($validated + ['plan' => config('tariffs.default')]);

        // The context goes first: the sample materials of the preset write
        // their purchase movements into this workspace.
        $this->context->set($tenant);

        $presets->apply($tenant, $validated['industry_preset'] ?? null);

        $ownerRole = $tenant->roles()->where('is_owner', true)->first();

        $membership = $request->user()->memberships()->create([
            'tenant_id' => $tenant->id,
            'role_id' => $ownerRole?->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $request->session()->put('tenant_id', $tenant->id);
        $this->context->set($tenant);

        return redirect()->route('dashboard');
    }

    /**
     * Display the active workspace selection page.
     */
    public function select(Request $request): View
    {
        return view('tenants.select', [
            'memberships' => $request->user()->memberships()->with('tenant')->get(),
        ]);
    }

    /**
     * Switch the active workspace.
     */
    public function switch(Request $request, Tenant $tenant): RedirectResponse
    {
        $membership = $request->user()->memberships()
            ->where('tenant_id', $tenant->id)
            ->with(['tenant', 'role.rolePermissions'])
            ->first();

        if (! $membership) {
            abort(403);
        }

        $request->session()->put('tenant_id', $tenant->id);
        $this->context->setMembership($membership);

        return redirect()->route('dashboard');
    }
}
