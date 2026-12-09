<?php

namespace App\Http\Controllers;

use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The dashboard is the orders screen (spec §8.1: orders are the main screen).
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, TenantContext $context, OrderController $orders): RedirectResponse|JsonResponse|View
    {
        $membershipCount = $request->user()->memberships()->count();

        if ($membershipCount === 0) {
            return redirect()->route('tenants.create');
        }

        if (! $context->tenantId()) {
            if ($membershipCount === 1) {
                $membership = $request->user()->memberships()
                    ->with(['tenant', 'role.rolePermissions'])
                    ->first();
                $context->setMembership($membership);
                $request->session()->put('tenant_id', $membership->tenant_id);
            } else {
                return redirect()->route('tenant.select');
            }
        }

        // A membership without a role has no orders.view — the empty placeholder
        // instead of the orders screen.
        if ($request->user()->scopeFor('orders.view') === null) {
            return view('dashboard');
        }

        return $orders->index($request);
    }
}
