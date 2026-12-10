<?php

namespace App\Support;

use App\Models\NotificationPref;

/**
 * Catalog of the notification events (spec §15.2): for every event — the
 * rights that define the recipients (any of them), the default subscription
 * mode and the financial flag. The MVP list is smaller than the catalog:
 * `task.changed`, `order.unpaid_after_shipment`, `digest.weekly` are
 * postponed (see DECISIONS).
 */
class NotificationEvents
{
    public const ORDER_CREATED = 'order.created';

    public const ORDER_STATUS_CHANGED = 'order.status_changed';

    public const ORDER_DUE_TODAY = 'order.due_today';

    public const ORDER_OVERDUE = 'order.overdue';

    public const ORDER_MARGIN_LOW = 'order.margin_low';

    public const STOCK_LOW = 'stock.low';

    public const STOCK_SHORTAGE_FOR_ORDER = 'stock.shortage_for_order';

    public const STOCK_WRITEOFF_SHORTAGE = 'stock.writeoff_shortage';

    public const TASK_ASSIGNED = 'task.assigned';

    public const PRICE_MARGIN_DROP = 'price.margin_drop';

    public const DIGEST_DAILY = 'digest.daily';

    /**
     * @return array<string, array{label: string, permissions: list<string>, mode: string, financial: bool}>
     */
    public static function all(): array
    {
        return [
            self::ORDER_CREATED => [
                'label' => 'Заказ создан',
                'permissions' => ['orders.view'],
                'mode' => NotificationPref::MODE_INSTANT,
                'financial' => false,
            ],
            // The assignee is added by the caller: his right may be the 'own'
            // scope of orders.view (spec §15.2).
            self::ORDER_STATUS_CHANGED => [
                'label' => 'Статус заказа изменён',
                'permissions' => ['orders.view'],
                'mode' => NotificationPref::MODE_INSTANT,
                'financial' => false,
            ],
            self::ORDER_OVERDUE => [
                'label' => 'Заказ просрочен',
                'permissions' => ['orders.view'],
                'mode' => NotificationPref::MODE_INSTANT,
                'financial' => false,
            ],
            self::ORDER_MARGIN_LOW => [
                'label' => 'Низкая маржа заказа',
                'permissions' => ['finance.view_profit'],
                'mode' => NotificationPref::MODE_INSTANT,
                'financial' => true,
            ],
            self::STOCK_LOW => [
                'label' => 'Материал заканчивается',
                'permissions' => ['stock.receive'],
                'mode' => NotificationPref::MODE_DIGEST,
                'financial' => false,
            ],
            self::STOCK_SHORTAGE_FOR_ORDER => [
                'label' => 'Не хватает под заказ',
                'permissions' => ['stock.receive'],
                'mode' => NotificationPref::MODE_INSTANT,
                'financial' => false,
            ],
            self::STOCK_WRITEOFF_SHORTAGE => [
                'label' => 'Не хватило при списании',
                'permissions' => ['stock.receive', 'orders.view'],
                'mode' => NotificationPref::MODE_INSTANT,
                'financial' => false,
            ],
            // The assignee of the task (the 'own' scope of tasks.view).
            self::TASK_ASSIGNED => [
                'label' => 'Назначено задание',
                'permissions' => ['tasks.view'],
                'mode' => NotificationPref::MODE_INSTANT,
                'financial' => false,
            ],
            self::PRICE_MARGIN_DROP => [
                'label' => 'Маржа упала ниже порога',
                'permissions' => ['finance.view_profit'],
                'mode' => NotificationPref::MODE_INSTANT,
                'financial' => true,
            ],
            self::DIGEST_DAILY => [
                'label' => 'Утренняя сводка (09:00)',
                'permissions' => ['finance.reports'],
                'mode' => NotificationPref::MODE_DIGEST,
                'financial' => false,
            ],
        ];
    }

    public static function exists(string $code): bool
    {
        return array_key_exists($code, self::all());
    }

    /** @return list<string> any of these rights makes the user a recipient */
    public static function permissions(string $code): array
    {
        return self::all()[$code]['permissions'] ?? [];
    }

    /** Default subscription mode without a `notification_prefs` row. */
    public static function mode(string $code): string
    {
        return self::all()[$code]['mode'] ?? NotificationPref::MODE_INSTANT;
    }

    /** The human name of the event for the cabinet screens (spec §15.4). */
    public static function label(string $code): string
    {
        return self::all()[$code]['label'] ?? $code;
    }

    public static function isFinancial(string $code): bool
    {
        return self::all()[$code]['financial'] ?? false;
    }
}
