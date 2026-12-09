<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TenantController extends Controller
{
    public function __construct(protected TenantContext $context)
    {
    }

    /**
     * Display the workspace creation form.
     */
    public function create(): View
    {
        return view('tenants.create');
    }

    /**
     * Store a new workspace and select it as active.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'industry_preset' => ['nullable', 'in:'.implode(',', array_keys(Tenant::INDUSTRY_PRESETS))],
        ]);

        $tenant = Tenant::create($validated);

        $request->user()->memberships()->create([
            'tenant_id' => $tenant->id,
            'role_id' => null,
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
        $isMember = $request->user()->memberships()->where('tenant_id', $tenant->id)->exists();

        if (! $isMember) {
            abort(403);
        }

        $request->session()->put('tenant_id', $tenant->id);
        $this->context->set($tenant);

        return redirect()->route('dashboard');
    }
}
