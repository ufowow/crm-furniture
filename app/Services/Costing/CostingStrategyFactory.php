<?php

namespace App\Services\Costing;

use App\Models\Tenant;

/**
 * Resolves the costing strategy of the workspace by
 * `tenants.settings.costing_method` (addendum №1 §2.6). Only «current» is
 * implemented: an unknown value falls back to it, the callers never read
 * `materials.price` directly.
 */
class CostingStrategyFactory
{
    /**
     * The settings value => the implementation. The other values of the spec
     * (FIFO, average) are not implemented yet — they would be added here.
     */
    protected const STRATEGIES = [
        'current' => CurrentPriceStrategy::class,
    ];

    public function for(?Tenant $tenant = null): CostingStrategy
    {
        // A container binding (a stub of the tests, a custom implementation)
        // wins over the settings — the substitution point of criterion 20.
        if (app()->bound(CostingStrategy::class)) {
            return app(CostingStrategy::class);
        }

        $method = is_array($tenant?->settings) ? ($tenant->settings['costing_method'] ?? 'current') : 'current';

        return app(self::STRATEGIES[$method] ?? CurrentPriceStrategy::class);
    }
}
