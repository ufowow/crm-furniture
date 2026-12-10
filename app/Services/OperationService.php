<?php

namespace App\Services;

use App\Models\Operation;
use App\Models\Tenant;
use App\Support\TenantSettings;

/**
 * Operations of the workspace (spec §4.2, addendum №1 §1): a reference like
 * materials, but without stock.
 */
class OperationService
{
    public function __construct(protected TenantSettings $settings) {}

    /**
     * The system operation «Работа» (addendum №1 §1.4): the hours of work are
     * a composition line of this operation. Its price is the hourly rate of
     * the workspace at the moment of creation; a later change of the rate does
     * not rewrite the price, it is edited like any other price (see DECISIONS).
     */
    public function ensureWorkOperation(Tenant $tenant): Operation
    {
        $existing = $tenant->operations()->firstWhere('is_system', true);

        return $existing ?? $tenant->operations()->create([
            'name' => Operation::WORK_NAME,
            'unit' => Operation::WORK_UNIT,
            'price' => $this->settings->hourlyRate($tenant),
            'kind' => Operation::KIND_INTERNAL,
            'is_active' => true,
            'is_system' => true,
        ]);
    }
}
