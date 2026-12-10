<?php

namespace Tests\Feature\Industry;

use App\Models\DocumentTemplate;
use App\Models\OrderStatus;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Industry presets (spec §7, criterion 11.1): the workspace created with a
 * preset gets the statuses, the terminology, the custom fields, the document
 * templates and the samples of its industry; without a preset — the legacy
 * defaults.
 */
class PresetTest extends TestCase
{
    use RefreshDatabase;

    public function test_metalworking_preset_gives_statuses_templates_terminology_and_samples(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/tenants', ['name' => 'Цех', 'industry_preset' => 'metalworking'])
            ->assertRedirect();

        $tenant = Tenant::query()->where('name', 'Цех')->sole();

        // The statuses of the metalworking set (spec §7).
        $statuses = $tenant->orderStatuses()->orderBy('position')->get();
        $this->assertSame(['new', 'in_progress', 'ready', 'shipped'], $statuses->pluck('key')->all());
        $this->assertSame(
            [OrderStatus::TRIGGER_WRITEOFF_MATERIALS],
            $statuses->firstWhere('key', 'in_progress')->triggers,
        );
        $this->assertSame(
            [OrderStatus::TRIGGER_ISSUE_RECEIPT],
            $statuses->firstWhere('key', 'shipped')->triggers,
        );

        // The two default templates: invoice + act (spec §11.1).
        $templates = $tenant->documentTemplates()->orderBy('type')->get();
        $this->assertSame([DocumentTemplate::TYPE_ACT, DocumentTemplate::TYPE_INVOICE], $templates->pluck('type')->all());
        $this->assertSame(['Акт выполненных работ', 'Счёт на оплату'], $templates->pluck('name')->all());

        // The terminology of the industry (spec §4.4).
        $this->assertSame('Изделие', $tenant->term('product', 'Продукт'));
        $this->assertSame('Заказ', $tenant->term('order', 'Наряд'));

        // The calculation settings go into tenants.settings (spec §7).
        $this->assertSame(TenantSettings::DEFAULT_HOURLY_RATE, $tenant->settings['hourly_rate']);
        $this->assertSame(TenantSettings::DEFAULT_MARKUP_PERCENT, (float) $tenant->settings['default_markup_percent']);
        $this->assertSame(TenantSettings::DEFAULT_OVERHEAD_PERCENT, (float) $tenant->settings['overhead_percent']);

        // The price of «Работа» is the hourly rate of the preset.
        $this->assertSame(TenantSettings::DEFAULT_HOURLY_RATE, $tenant->operations()->where('is_system', true)->sole()->price);

        // The product fields of the industry (spec §7: размеры, покрытие).
        $fields = $tenant->customFieldDefs()->orderBy('position')->get();
        $this->assertSame(['Размеры', 'Покрытие'], $fields->pluck('label')->all());
        $this->assertSame(['product', 'product'], $fields->pluck('entity')->all());

        // The samples are real records: the product with its composition, the
        // materials with prices and a purchase movement, the operations.
        $product = $tenant->products()->sole();
        $this->assertSame('Стол', $product->name);
        $this->assertSame(4, $product->lines()->count());

        $material = $tenant->materials()->where('name', 'Труба 20×20')->sole();
        $this->assertSame(15000, $material->price);
        $this->assertSame(50.0, (float) $material->stock_qty);
        $movement = $material->movements()->sole();
        $this->assertSame(StockMovement::REASON_PURCHASE, $movement->reason);
        $this->assertSame(50.0, (float) $movement->qty);

        $this->assertSame(2, $tenant->operations()->where('is_system', false)->count());
    }

    public function test_auto_repair_preset_gives_its_own_statuses_terminology_and_samples(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/tenants', ['name' => 'Сервис', 'industry_preset' => 'auto_repair'])
            ->assertRedirect();

        $tenant = Tenant::query()->where('name', 'Сервис')->sole();

        // The statuses of the auto repair set (spec §7): the write-off on the
        // repair, the receipt on the issue (the final status).
        $statuses = $tenant->orderStatuses()->orderBy('position')->get()->keyBy('key');
        $this->assertSame(
            ['acceptance', 'diagnostics', 'approval', 'repair', 'issue'],
            $statuses->keys()->all(),
        );
        $this->assertTrue($statuses->get('acceptance')->is_initial);
        $this->assertSame(
            [OrderStatus::TRIGGER_WRITEOFF_MATERIALS],
            $statuses->get('repair')->triggers,
        );
        $this->assertTrue($statuses->get('issue')->is_final);
        $this->assertSame(
            [OrderStatus::TRIGGER_ISSUE_RECEIPT],
            $statuses->get('issue')->triggers,
        );

        // The terminology of the industry (spec §7).
        $this->assertSame('Услуга', $tenant->term('product', 'Изделие'));
        $this->assertSame('Заказ-наряд', $tenant->term('order', 'Заказ'));
        $this->assertSame('Запчасти и расходники', $tenant->term('composition', 'Материалы'));

        // The normo-hour is the hourly rate of the preset.
        $this->assertSame(150000, $tenant->settings['hourly_rate']);
        $this->assertSame(150000, $tenant->operations()->where('is_system', true)->sole()->price);

        // The fields sit on the asset of service (spec §7: the car with its
        // plate number, VIN and mileage).
        $fields = $tenant->customFieldDefs()->orderBy('position')->get();
        $this->assertSame(['asset', 'asset', 'asset'], $fields->pluck('entity')->all());
        $this->assertSame(['Гос. номер', 'VIN', 'Пробег'], $fields->pluck('label')->all());

        // The samples: the service, its composition (material + 0.5 normo-hour)
        // and the car.
        $product = $tenant->products()->sole();
        $this->assertSame('Замена масла', $product->name);

        $lines = $product->lines()->orderBy('position')->get();
        $this->assertSame(4.0, (float) $lines->firstWhere('line_type', 'material')->qty);
        $this->assertSame(0.5, (float) $lines->firstWhere('line_type', 'operation')->qty);

        $asset = $tenant->assets()->sole();
        $this->assertSame('Toyota Camry 2015', $asset->title);
        $this->assertSame('А123ВС77', $asset->custom_fields['plate_number']);

        // The template names follow the industry, the types stay fixed.
        $templates = $tenant->documentTemplates()->orderBy('type')->pluck('name', 'type');
        $this->assertSame('Заказ-наряд на оплату', $templates->get(DocumentTemplate::TYPE_INVOICE));
    }

    public function test_workspace_without_preset_gets_the_legacy_defaults(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/tenants', ['name' => 'Мастерская'])
            ->assertRedirect();

        $tenant = Tenant::query()->where('name', 'Мастерская')->sole();

        // The same defaults the workspaces got before the presets (spec §7).
        $this->assertSame(
            ['new', 'in_progress', 'ready', 'shipped'],
            $tenant->orderStatuses()->orderBy('position')->pluck('key')->all(),
        );
        $this->assertSame(2, $tenant->documentTemplates()->count());
        $this->assertSame(1, $tenant->operations()->count());

        // …and nothing the presets add: no terminology, no fields, no samples.
        $this->assertArrayNotHasKey('terminology', $tenant->settings ?? []);
        $this->assertSame(0, $tenant->customFieldDefs()->count());
        $this->assertSame(0, $tenant->products()->count());
        $this->assertSame(0, $tenant->materials()->count());
        $this->assertSame(0, $tenant->assets()->count());
    }
}
