<?php

namespace App\Services;

use App\Models\OrderStatus;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

class OrderStatusService
{
    /**
     * Default statuses of the metalworking preset (spec §7), created with
     * every new workspace. They stay fully editable by the user afterwards.
     *
     * @return array<int, array{key: string, name: string, color: string, position: int, is_initial: bool, is_final: bool, triggers: list<string>}>
     */
    public static function defaults(): array
    {
        return [
            ['key' => 'new', 'name' => 'Новый', 'color' => '#3b82f6', 'position' => 1, 'is_initial' => true, 'is_final' => false, 'triggers' => []],
            ['key' => 'in_progress', 'name' => 'В работе', 'color' => '#f59e0b', 'position' => 2, 'is_initial' => false, 'is_final' => false, 'triggers' => [OrderStatus::TRIGGER_WRITEOFF_MATERIALS]],
            ['key' => 'ready', 'name' => 'Готов', 'color' => '#22c55e', 'position' => 3, 'is_initial' => false, 'is_final' => false, 'triggers' => []],
            ['key' => 'shipped', 'name' => 'Отгружен', 'color' => '#9ca3af', 'position' => 4, 'is_initial' => false, 'is_final' => true, 'triggers' => [OrderStatus::TRIGGER_ISSUE_RECEIPT]],
        ];
    }

    /**
     * Create the default statuses for a new workspace. Without an argument —
     * the metalworking set (spec §7); an industry preset passes its own
     * statuses through `IndustryPresetService`.
     *
     * @param  list<array{key: string, name: string, color: string, position: int, is_initial: bool, is_final: bool, triggers: list<string>}>|null  $statuses
     * @return list<OrderStatus>
     */
    public function createDefaults(Tenant $tenant, ?array $statuses = null): array
    {
        return DB::transaction(function () use ($tenant, $statuses): array {
            return array_map(
                fn (array $status) => $tenant->orderStatuses()->create($status),
                $statuses ?? self::defaults(),
            );
        });
    }

    /**
     * Status a new order starts at: the initial one, or simply the first by
     * position when the user removed the initial mark.
     */
    public function initial(Tenant $tenant): ?OrderStatus
    {
        return $tenant->orderStatuses()
            ->orderByDesc('is_initial')
            ->orderBy('position')
            ->first();
    }
}
