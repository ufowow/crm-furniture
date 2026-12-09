<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * Workspace calculation settings (spec §4.1 tenants.settings, §5 formulas).
 *
 * Money is stored in kopecks (integer), quantities are decimal(12,3),
 * percentages are plain numbers (10 means 10 %).
 */
class TenantSettings
{
    /** Kopecks per hour of work: 100000 = 1000 ₽. */
    public const DEFAULT_HOURLY_RATE = 100000;

    public const DEFAULT_OVERHEAD_PERCENT = 10.0;

    public const DEFAULT_MARKUP_PERCENT = 30.0;

    /** Margin below this value is highlighted (spec §5 rule 4). */
    public const DEFAULT_LOW_MARGIN_THRESHOLD_PERCENT = 20.0;

    /** Price rounding step in kopecks: 5000 = 50 ₽. */
    public const DEFAULT_ROUNDING_STEP = 5000;

    public function __construct(protected TenantContext $context) {}

    /**
     * Active workspace; used when the caller does not pass one explicitly.
     */
    public function tenant(): ?Tenant
    {
        return $this->context->tenant();
    }

    public function hourlyRate(?Tenant $tenant = null): int
    {
        return (int) ($this->settings($tenant)['hourly_rate'] ?? self::DEFAULT_HOURLY_RATE);
    }

    public function overheadPercent(?Tenant $tenant = null): float
    {
        return (float) ($this->settings($tenant)['overhead_percent'] ?? self::DEFAULT_OVERHEAD_PERCENT);
    }

    /**
     * Markup for products without their own markup_percent.
     */
    public function defaultMarkupPercent(?Tenant $tenant = null): float
    {
        return (float) ($this->settings($tenant)['default_markup_percent'] ?? self::DEFAULT_MARKUP_PERCENT);
    }

    public function lowMarginThresholdPercent(?Tenant $tenant = null): float
    {
        return (float) ($this->settings($tenant)['low_margin_threshold_percent'] ?? self::DEFAULT_LOW_MARGIN_THRESHOLD_PERCENT);
    }

    /**
     * Price rounding step in kopecks (0 or less — do not round).
     */
    public function roundingStep(?Tenant $tenant = null): int
    {
        return (int) ($this->settings($tenant)['rounding_step'] ?? self::DEFAULT_ROUNDING_STEP);
    }

    /**
     * @return array<string, mixed>
     */
    protected function settings(?Tenant $tenant): array
    {
        $tenant ??= $this->context->tenant();

        $settings = $tenant?->settings;

        return is_array($settings) ? $settings : [];
    }
}
