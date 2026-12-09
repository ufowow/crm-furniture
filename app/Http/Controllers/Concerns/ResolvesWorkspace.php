<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Tenant;

/**
 * Shared helper of workspace controllers: the active workspace is required
 * for every request that touches workspace data (spec §13).
 */
trait ResolvesWorkspace
{
    /**
     * Active workspace of the request, or 403 when none is selected.
     */
    protected function requireTenant(): Tenant
    {
        $tenant = $this->context->tenant();

        abort_if($tenant === null, 403, 'Мастерская не выбрана.');

        return $tenant;
    }
}
