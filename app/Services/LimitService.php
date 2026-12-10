<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Tenant;
use App\Support\TenantSettings;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The limits of the workspace tariff (spec §10). The limits are the rows of
 * `config/tariffs.php`, not conditions in the code: a new tariff is a new
 * row of the config.
 */
class LimitService
{
    public const USERS = 'max_users';

    public const ORDERS_PER_MONTH = 'max_orders_per_month';

    public const CUSTOM_ROLES = 'allow_custom_roles';

    /**
     * True when the action of the key is allowed for the workspace tariff.
     * A null limit means «without a limit»; an unknown key or an unknown
     * tariff is allowed (the config is the source of truth, a missing row is
     * not a restriction).
     */
    public function check(Tenant $tenant, string $key): bool
    {
        if ($key === self::CUSTOM_ROLES) {
            return (bool) ($this->plan($tenant)[self::CUSTOM_ROLES] ?? false);
        }

        $limit = $this->limit($tenant, $key);

        if ($limit === null) {
            return true;
        }

        return $this->usage($tenant, $key) < $limit;
    }

    /**
     * The check with the Russian message for the screen (spec §13): thrown
     * as a validation error — 422 for the API.
     */
    public function assertAllowed(Tenant $tenant, string $key): void
    {
        if ($this->check($tenant, $key)) {
            return;
        }

        throw ValidationException::withMessages([
            $key => $this->violationMessage($tenant, $key),
        ]);
    }

    public function violationMessage(Tenant $tenant, string $key): string
    {
        $plan = $this->plan($tenant);
        $name = (string) ($plan['name'] ?? $tenant->plan);
        $limit = $this->limit($tenant, $key);

        return match ($key) {
            self::USERS => __('Тариф «:name»: не больше :limit :word. Обновите тариф в настройках.', [
                'name' => $name,
                'limit' => $limit,
                'word' => $this->usersWord((int) $limit),
            ]),
            self::ORDERS_PER_MONTH => __('Тариф «:name»: не больше :limit заказов в месяц. Обновите тариф в настройках.', [
                'name' => $name, 'limit' => $limit,
            ]),
            default => __('Тариф «:name»: свои роли недоступны. Обновите тариф в настройках.', ['name' => $name]),
        };
    }

    /** 1 → «пользователя», 3 → «пользователей». */
    protected function usersWord(int $limit): string
    {
        return $limit % 10 === 1 && $limit % 100 !== 11 ? 'пользователя' : 'пользователей';
    }

    /**
     * The current value against the limit: the members of the workspace or
     * the orders of the current calendar month (of the workspace time zone).
     */
    public function usage(Tenant $tenant, string $key): int
    {
        return match ($key) {
            self::USERS => (int) $tenant->memberships()->count(),
            self::ORDERS_PER_MONTH => Order::query()
                ->where('tenant_id', $tenant->id)
                ->where('created_at', '>=', Carbon::now($this->timezone($tenant))->startOfMonth())
                ->count(),
            default => 0,
        };
    }

    /**
     * @return array<string, mixed>|null the row of the tariff in the config
     */
    public function plan(Tenant $tenant): ?array
    {
        return config("tariffs.plans.{$tenant->plan}");
    }

    /**
     * @return int|string|null the limit value, null = without a limit
     */
    protected function limit(Tenant $tenant, string $key): int|string|null
    {
        return $this->plan($tenant)[$key] ?? null;
    }

    protected function timezone(Tenant $tenant): string
    {
        return app(TenantSettings::class)->timeZone($tenant);
    }
}
