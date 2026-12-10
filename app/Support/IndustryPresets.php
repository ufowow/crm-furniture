<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\CustomFieldDef;
use App\Models\DocumentTemplate;
use App\Models\Operation;
use App\Models\OrderStatus;
use App\Models\ProductLine;
use App\Services\OrderStatusService;

/**
 * Industry presets (spec §7): data, not code — a new industry is a new array
 * here, without touching the services. The workspace without an industry
 * preset (the «Не выбрано» option of the form) gets `base()`: the defaults
 * that existed before the presets (DECISIONS 29), without terminology,
 * custom fields and samples.
 *
 * Structure of a preset:
 * - terminology       — key => name, spec §4.4 (empty keys fall back to defaults);
 * - settings          — the calculation settings written into tenants.settings;
 * - order_statuses    — the statuses of the workspace (spec §4.3);
 * - document_templates— [type, name], the HTML body comes from DocumentTemplateService::defaults();
 * - custom_field_defs — the fields of the entities (spec §4.4);
 * - sample_*          — the real records of the examples (criterion 11.1).
 */
class IndustryPresets
{
    /** The workspace without a preset: the legacy defaults. */
    public const DEFAULT = 'metalworking';

    /**
     * Preset by the industry key, null for no preset / unknown key.
     *
     * @return array<string, mixed>|null
     */
    public static function find(?string $key): ?array
    {
        $presets = self::all();

        return $key === null ? null : ($presets[$key] ?? null);
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'metalworking' => self::metalworking(),
            'auto_repair' => self::autoRepair(),
        ];
    }

    /**
     * The legacy defaults of a workspace created without a preset: statuses
     * and templates of the metalworking set, nothing else (the settings fall
     * back to the constants of TenantSettings, see DECISIONS).
     *
     * @return array<string, mixed>
     */
    public static function base(): array
    {
        return [
            'terminology' => [],
            'settings' => [],
            'order_statuses' => OrderStatusService::defaults(),
            'document_templates' => self::templateTypes(['Счёт на оплату', 'Акт выполненных работ']),
            'custom_field_defs' => [],
            'sample_materials' => [],
            'sample_operations' => [],
            'sample_products' => [],
            'sample_assets' => [],
        ];
    }

    /**
     * Metalworking: the defaults the workspaces got before the presets
     * (spec §7, criterion 11.1), plus the terminology, the product fields and
     * the sample nomenclature.
     *
     * @return array<string, mixed>
     */
    public static function metalworking(): array
    {
        return [
            'terminology' => [
                'product' => 'Изделие',
                'order' => 'Заказ',
                'composition' => 'Материалы',
                'work' => 'Часы по ставке',
            ],
            'settings' => [
                'hourly_rate' => TenantSettings::DEFAULT_HOURLY_RATE,
                'overhead_percent' => TenantSettings::DEFAULT_OVERHEAD_PERCENT,
                'default_markup_percent' => TenantSettings::DEFAULT_MARKUP_PERCENT,
                'low_margin_threshold_percent' => TenantSettings::DEFAULT_LOW_MARGIN_THRESHOLD_PERCENT,
            ],
            'order_statuses' => OrderStatusService::defaults(),
            'document_templates' => self::templateTypes(['Счёт на оплату', 'Акт выполненных работ']),
            'custom_field_defs' => [
                ['entity' => CustomFieldDef::ENTITY_PRODUCT, 'key' => 'dimensions', 'label' => 'Размеры', 'type' => CustomFieldDef::TYPE_TEXT, 'options' => null, 'required' => false, 'position' => 1],
                ['entity' => CustomFieldDef::ENTITY_PRODUCT, 'key' => 'coating', 'label' => 'Покрытие', 'type' => CustomFieldDef::TYPE_TEXT, 'options' => null, 'required' => false, 'position' => 2],
            ],
            'sample_materials' => [
                ['name' => 'Труба 20×20', 'unit' => 'м', 'price' => 15000, 'stock_qty' => 50.0, 'min_stock_qty' => 10.0],
                ['name' => 'Лист 3 мм', 'unit' => 'м²', 'price' => 35000, 'stock_qty' => 20.0, 'min_stock_qty' => 5.0],
                ['name' => 'Краска порошковая', 'unit' => 'кг', 'price' => 60000, 'stock_qty' => 10.0, 'min_stock_qty' => 2.0],
            ],
            'sample_operations' => [
                ['name' => 'Лазерная резка', 'unit' => 'см реза', 'price' => 1500],
                ['name' => 'Порошковая покраска', 'unit' => 'изделие', 'price' => 250000],
            ],
            'sample_products' => [
                [
                    'name' => 'Стол',
                    'description' => 'Пример изделия: посчитайте цену по техкарте',
                    'lines' => [
                        ['line_type' => ProductLine::TYPE_MATERIAL, 'name' => 'Труба 20×20', 'qty' => 2.0],
                        ['line_type' => ProductLine::TYPE_OPERATION, 'name' => 'Лазерная резка', 'qty' => 340.0],
                        ['line_type' => ProductLine::TYPE_OPERATION, 'name' => 'Порошковая покраска', 'qty' => 1.0],
                        ['line_type' => ProductLine::TYPE_OPERATION, 'name' => Operation::SYSTEM_LINE, 'qty' => 3.5],
                    ],
                ],
            ],
            'sample_assets' => [],
        ];
    }

    /**
     * Auto repair shop (spec §7): services instead of products, the work
     * order instead of the order, the car as the asset of service.
     *
     * @return array<string, mixed>
     */
    public static function autoRepair(): array
    {
        return [
            'terminology' => [
                'product' => 'Услуга',
                'order' => 'Заказ-наряд',
                'composition' => 'Запчасти и расходники',
                'work' => 'Нормо-часы',
                'asset' => 'Автомобиль',
            ],
            'settings' => [
                'hourly_rate' => 150000, // 1500 ₽ per normo-hour, kopecks
                'overhead_percent' => TenantSettings::DEFAULT_OVERHEAD_PERCENT,
                'default_markup_percent' => TenantSettings::DEFAULT_MARKUP_PERCENT,
                'low_margin_threshold_percent' => TenantSettings::DEFAULT_LOW_MARGIN_THRESHOLD_PERCENT,
            ],
            'order_statuses' => [
                ['key' => 'acceptance', 'name' => 'Приёмка', 'color' => '#3b82f6', 'position' => 1, 'is_initial' => true, 'is_final' => false, 'triggers' => []],
                ['key' => 'diagnostics', 'name' => 'Диагностика', 'color' => '#0ea5e9', 'position' => 2, 'is_initial' => false, 'is_final' => false, 'triggers' => []],
                ['key' => 'approval', 'name' => 'Согласование', 'color' => '#f59e0b', 'position' => 3, 'is_initial' => false, 'is_final' => false, 'triggers' => []],
                ['key' => 'repair', 'name' => 'Ремонт', 'color' => '#f97316', 'position' => 4, 'is_initial' => false, 'is_final' => false, 'triggers' => [OrderStatus::TRIGGER_WRITEOFF_MATERIALS]],
                ['key' => 'issue', 'name' => 'Выдача', 'color' => '#9ca3af', 'position' => 5, 'is_initial' => false, 'is_final' => true, 'triggers' => [OrderStatus::TRIGGER_ISSUE_RECEIPT]],
            ],
            'document_templates' => self::templateTypes(['Заказ-наряд на оплату', 'Акт выполненных работ']),
            'custom_field_defs' => [
                ['entity' => CustomFieldDef::ENTITY_ASSET, 'key' => 'plate_number', 'label' => 'Гос. номер', 'type' => CustomFieldDef::TYPE_TEXT, 'options' => null, 'required' => false, 'position' => 1],
                ['entity' => CustomFieldDef::ENTITY_ASSET, 'key' => 'vin', 'label' => 'VIN', 'type' => CustomFieldDef::TYPE_TEXT, 'options' => null, 'required' => false, 'position' => 2],
                ['entity' => CustomFieldDef::ENTITY_ASSET, 'key' => 'mileage', 'label' => 'Пробег', 'type' => CustomFieldDef::TYPE_NUMBER, 'options' => null, 'required' => false, 'position' => 3],
            ],
            'sample_materials' => [
                ['name' => 'Масло моторное 5W-40', 'unit' => 'л', 'price' => 55000, 'stock_qty' => 20.0, 'min_stock_qty' => 10.0],
                ['name' => 'Масляный фильтр', 'unit' => 'шт', 'price' => 60000, 'stock_qty' => 10.0, 'min_stock_qty' => 4.0],
                ['name' => 'Тормозные колодки', 'unit' => 'компл', 'price' => 250000, 'stock_qty' => 4.0, 'min_stock_qty' => 2.0],
            ],
            'sample_operations' => [],
            'sample_products' => [
                [
                    'name' => 'Замена масла',
                    'description' => 'Пример услуги: масло и работа 0,5 нормо-часа',
                    'lines' => [
                        ['line_type' => ProductLine::TYPE_MATERIAL, 'name' => 'Масло моторное 5W-40', 'qty' => 4.0],
                        ['line_type' => ProductLine::TYPE_OPERATION, 'name' => Operation::SYSTEM_LINE, 'qty' => 0.5],
                    ],
                ],
            ],
            'sample_assets' => [
                ['type' => Asset::TYPE_VEHICLE, 'title' => 'Toyota Camry 2015', 'custom_fields' => ['plate_number' => 'А123ВС77', 'vin' => 'XW8ZZZ61ZJG000000', 'mileage' => 185000]],
            ],
        ];
    }

    /**
     * The templates of a preset are `[type, name]` pairs: the types are fixed
     * in the system (invoice/act), the names follow the industry (spec §7).
     *
     * @param  list<string>  $names  in the order invoice, act
     * @return list<array{type: string, name: string}>
     */
    protected static function templateTypes(array $names): array
    {
        return [
            ['type' => DocumentTemplate::TYPE_INVOICE, 'name' => $names[0]],
            ['type' => DocumentTemplate::TYPE_ACT, 'name' => $names[1]],
        ];
    }
}
