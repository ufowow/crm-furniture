<?php

namespace App\Http\Controllers;

use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, TenantContext $context): RedirectResponse|View
    {
        $membershipCount = $request->user()->memberships()->count();

        if ($membershipCount === 0) {
            return redirect()->route('tenants.create');
        }

        if (! $context->tenantId()) {
            if ($membershipCount === 1) {
                $membership = $request->user()->memberships()->with('tenant')->first();
                $context->set($membership->tenant);
                $request->session()->put('tenant_id', $membership->tenant_id);
            } else {
                return redirect()->route('tenant.select');
            }
        }

        return view('orders.index');
    }
}
