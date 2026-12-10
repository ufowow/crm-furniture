<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Carbon;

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

    /** The workspace time zone: the scheduler and the quiet hours (spec §15.4). */
    public const DEFAULT_TIMEZONE = 'Europe/Moscow';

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
     * The deviation of a price change that raises the alert (spec §5 rule 10,
     * §15.2): null — the alert is off.
     */
    public function priceAlertPercent(?Tenant $tenant = null): ?float
    {
        $value = $this->settings($tenant)['price_alert_percent'] ?? null;

        return $value === null ? null : (float) $value;
    }

    /**
     * Time zone of the workspace (spec §15.4): the schedule of the digests
     * and the borders of the quiet hours.
     */
    public function timeZone(?Tenant $tenant = null): string
    {
        $value = $this->settings($tenant)['timezone'] ?? null;

        return is_string($value) && $value !== '' ? $value : self::DEFAULT_TIMEZONE;
    }

    /**
     * The «now» of the workspace: the local date and time of its time zone.
     */
    public function now(?Tenant $tenant = null): Carbon
    {
        return Carbon::now($this->timeZone($tenant));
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
