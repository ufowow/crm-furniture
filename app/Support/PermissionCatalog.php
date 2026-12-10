<?php

namespace App\Support;

/**
 * Global permission catalog (spec §6.3).
 *
 * Single source of truth: the seeder fills the `permissions` table from it,
 * the Gate defines an ability per code, and the roles API returns it to the UI.
 */
class PermissionCatalog
{
    /**
     * @return array<int, array{code: string, module: string, description: string, supports_own_scope: bool}>
     */
    public static function definitions(): array
    {
        return array_map(
            fn (array $definition) => [
                'code' => $definition[0],
                'module' => $definition[1],
                'description' => $definition[2],
                'supports_own_scope' => $definition[3],
            ],
            self::rows(),
        );
    }

    /**
     * Module keys with Russian labels for the UI.
     *
     * @return array<string, string>
     */
    public static function modules(): array
    {
        return [
            'orders' => 'Заказы',
            'tasks' => 'Задания',
            'products' => 'Изделия и услуги',
            'operations' => 'Операции',
            'stock' => 'Склад',
            'clients' => 'Клиенты',
            'documents' => 'Документы',
            'finance' => 'Финансы',
            'settings' => 'Настройки',
        ];
    }

    public static function exists(string $code): bool
    {
        return array_key_exists($code, self::definitionsByCode());
    }

    public static function supportsOwnScope(string $code): bool
    {
        return self::definitionsByCode()[$code]['supports_own_scope'] ?? false;
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(self::definitionsByCode());
    }

    /** @return array<string, array{code: string, module: string, description: string, supports_own_scope: bool}> */
    private static function definitionsByCode(): array
    {
        static $byCode = null;

        return $byCode ??= array_column(self::definitions(), null, 'code');
    }

    /**
     * [code, module, description, supports_own_scope].
     *
     * @return array<int, array{0: string, 1: string, 2: string, 3: bool}>
     */
    private static function rows(): array
    {
        return [
            // Заказы
            ['orders.view', 'orders', 'Просмотр заказов', true],
            ['orders.create', 'orders', 'Создание заказов', false],
            ['orders.edit', 'orders', 'Редактирование заказов', true],
            ['orders.delete', 'orders', 'Удаление заказов', false],
            ['orders.change_status', 'orders', 'Смена статуса заказа', true],
            ['orders.edit_fact', 'orders', 'Правка фактической себестоимости заказа', false],
            // Задания
            ['tasks.view', 'tasks', 'Просмотр заданий', true],
            ['tasks.take', 'tasks', 'Взять задание в работу', true],
            ['tasks.complete', 'tasks', 'Завершить задание', true],
            ['tasks.assign', 'tasks', 'Назначение исполнителей', false],
            // Изделия и услуги
            ['products.view', 'products', 'Просмотр изделий и услуг', false],
            ['products.edit', 'products', 'Редактирование изделий и услуг', false],
            ['products.view_cost', 'products', 'Просмотр себестоимости изделий', false],
            // Операции
            ['operations.view', 'operations', 'Просмотр операций', false],
            ['operations.edit', 'operations', 'Редактирование операций', false],
            // Склад
            ['stock.view', 'stock', 'Просмотр склада', false],
            ['stock.edit', 'stock', 'Редактирование склада', false],
            ['stock.receive', 'stock', 'Приход материалов', false],
            // Клиенты
            ['clients.view', 'clients', 'Просмотр клиентов', false],
            ['clients.edit', 'clients', 'Редактирование клиентов', false],
            // Документы
            ['documents.view', 'documents', 'Просмотр документов', true],
            ['documents.generate', 'documents', 'Генерация документов', false],
            ['documents.send', 'documents', 'Отправка документов клиенту', false],
            // Финансы
            ['finance.view_cost', 'finance', 'Просмотр себестоимости и закупочных цен', false],
            ['finance.view_profit', 'finance', 'Просмотр прибыли', false],
            ['finance.reports', 'finance', 'Финансовые отчёты', false],
            // Настройки
            ['settings.manage', 'settings', 'Управление настройками мастерской', false],
            ['roles.manage', 'settings', 'Управление ролями', false],
            ['users.manage', 'settings', 'Управление сотрудниками', false],
            ['presets.manage', 'settings', 'Управление отраслевыми пресетами', false],
        ];
    }
}
