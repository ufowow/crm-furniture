<?php

namespace App\Http\Middleware;

use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantSelected
{
    public function __construct(protected TenantContext $context)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $tenantId = $request->session()->get('tenant_id');

        if ($user && $tenantId) {
            $membership = $user->memberships()->where('tenant_id', $tenantId)->first();

            if ($membership?->tenant) {
                $this->context->set($membership->tenant);
            }
        }

        return $next($request);
    }
}
