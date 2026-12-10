<?php

namespace Tests\Feature\Settings;

use App\Models\Asset;
use App\Models\Client;
use App\Models\CustomFieldDef;
use App\Models\Material;
use App\Models\Order;
use App\Models\Product;
use App\Services\OperationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The workspace settings screen (spec §8.7): the calculation settings used by
 * the calculations, the terminology dictionary that renames the concepts on
 * the screens (spec §4.4), the CRUD of the custom field definitions. The
 * whole screen follows settings.manage.
 */
class SettingsTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    public function test_owner_sees_the_settings_blocks_and_the_nav_link(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->get('/settings')
            ->assertOk()
            ->assertSee('Расчёт')
            ->assertSee('Ставка часа')
            ->assertSee('Накладные расходы')
            ->assertSee('Наценка по умолчанию')
            ->assertSee('Порог маржи')
            ->assertSee('Шаг округления')
            ->assertSee('Порог предупреждения о ценах')
            ->assertSee('Способ учёта цен')
            ->assertSee('По текущей цене закупки')
            ->assertSee('Терминология')
            ->assertSee('Свои поля')
            ->assertSee('href="'.route('settings.edit').'"', false);

        // The defaults of the workspace (spec §5): 10 % overhead, 30 % markup.
        $this->actAsMember($owner, $tenant)->get('/settings')->assertOk()->assertSee('value="10"', false);
    }

    public function test_screen_requires_the_settings_right(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        // The manager keeps no settings.manage (spec §6.4).
        $manager = $this->addMember($tenant, $this->roleByName($tenant, 'Менеджер'));

        $this->actAsMember($manager, $tenant)->get('/settings')->assertForbidden();
        $this->actAsMember($manager, $tenant)->patch('/settings', ['hourly_rate' => 1])->assertForbidden();
        $this->actAsMember($manager, $tenant)
            ->post('/settings/fields', ['entity' => 'client', 'label' => 'ИНН', 'type' => 'text'])
            ->assertForbidden();
        $this->assertSame(0, CustomFieldDef::query()->where('tenant_id', $tenant->id)->count());

        // The link of the sidebar is hidden without the right too.
        $this->actAsMember($manager, $tenant)->get('/orders')->assertOk()
            ->assertDontSee('href="'.route('settings.edit').'"', false);
    }

    public function test_saved_calculation_settings_drive_the_calculations(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        // The rate goes first: the price of the future «Работа» takes it (spec §5).
        $this->actAsMember($owner, $tenant)
            ->patch('/settings', [
                'hourly_rate' => 200000, // 2000 ₽
                'overhead_percent' => 0,
                'default_markup_percent' => 0,
                'low_margin_threshold_percent' => 20,
                'rounding_step' => 0,
                'costing_method' => 'current',
            ])
            ->assertRedirect(route('settings.edit'))
            ->assertSessionHas('success');

        $tenant = $tenant->fresh();
        $this->assertSame(200000, $tenant->settings['hourly_rate']);
        $this->assertSame(200000, app(OperationService::class)->ensureWorkOperation($tenant)->price);

        // 2 m × 1000 ₽ + 2 h × 2000 ₽ = 6000 ₽: without overhead, without markup, without rounding.
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'unit' => 'м', 'price' => 100000]);
        $product = Product::factory()->create(['tenant_id' => $tenant->id]);
        $this->addMaterialLine($product, $material->id, 2);
        $this->addWorkLine($product, $tenant, 2);

        $this->actAsMember($owner, $tenant)->get('/products')->assertOk()->assertSee('6 000,00');
    }

    public function test_terminology_renames_the_labels_of_the_screens(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->patch('/settings/terminology', ['term_order' => 'Заказ-наряд', 'term_product' => 'Услуга'])
            ->assertRedirect(route('settings.edit'))
            ->assertSessionHas('success');

        $this->assertSame('Заказ-наряд', $tenant->fresh()->term('order', 'Заказ'));

        // The screens of orders and products follow the dictionary (spec §4.4);
        // the word is shown as it was entered, without inflections (assumption).
        $this->actAsMember($owner, $tenant)->get('/orders')->assertOk()
            ->assertSee('Заказ-наряд')
            ->assertSee('Новый заказ-наряд');
        $this->actAsMember($owner, $tenant)->get('/products')->assertOk()
            ->assertSee('Услуга')
            ->assertSee('Услуга мастерской')
            ->assertDontSee('Изделия');

        // An empty field resets the word: the entry leaves the dictionary.
        $this->actAsMember($owner, $tenant)
            ->patch('/settings/terminology', ['term_order' => 'Заказ-наряд', 'term_product' => '']);
        $this->actAsMember($owner, $tenant)->get('/products')->assertOk()->assertSee('Изделия');
    }

    public function test_custom_field_defs_are_created_edited_and_deleted_via_html(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        // The key is generated from the label on the server (spec §4.4).
        $this->actAsMember($owner, $tenant)
            ->post('/settings/fields', ['entity' => 'product', 'label' => 'Размеры', 'type' => 'text'])
            ->assertRedirect(route('settings.edit'))
            ->assertSessionHasNoErrors();

        $def = CustomFieldDef::query()->where('tenant_id', $tenant->id)->sole();
        $this->assertSame('razmery', $def->key);
        $this->assertSame('Размеры', $def->label);
        $this->assertSame(1, $def->position);
        $this->assertTrue($def->is_active);

        // The second «Размеры» gets a unique key inside the entity.
        $this->actAsMember($owner, $tenant)
            ->post('/settings/fields', ['entity' => 'product', 'label' => 'Размеры', 'type' => 'text']);
        $this->assertSame(
            ['razmery', 'razmery-2'],
            CustomFieldDef::query()->where('tenant_id', $tenant->id)->orderBy('id')->pluck('key')->all(),
        );

        // The options of a select go in «через запятую»; the other types drop them.
        $this->actAsMember($owner, $tenant)
            ->post('/settings/fields', [
                'entity' => 'client', 'label' => 'Источник', 'type' => 'select', 'options' => 'Реклама, Друзья ',
            ]);
        $select = CustomFieldDef::query()->where('tenant_id', $tenant->id)->where('entity', 'client')->sole();
        $this->assertSame(['Реклама', 'Друзья'], $select->options);

        $this->actAsMember($owner, $tenant)
            ->post('/settings/fields', ['entity' => 'client', 'label' => 'Откуда', 'type' => 'text', 'options' => 'а, б']);
        $this->assertNull(CustomFieldDef::query()->where('tenant_id', $tenant->id)->where('label', 'Откуда')->sole()->options);

        // A select without the options is an error.
        $this->actAsMember($owner, $tenant)
            ->post('/settings/fields', ['entity' => 'client', 'label' => 'Пусто', 'type' => 'select', 'options' => ''])
            ->assertSessionHasErrors('options');

        // The edit: the entity and the key do not change, the flag hides the field.
        $this->actAsMember($owner, $tenant)
            ->patch("/settings/fields/{$def->id}", ['label' => 'Габариты', 'type' => 'number', 'required' => 1, 'is_active' => 0])
            ->assertRedirect(route('settings.edit'))
            ->assertSessionHasNoErrors();

        $def->refresh();
        $this->assertSame('Габариты', $def->label);
        $this->assertSame('razmery', $def->key);
        $this->assertSame('number', $def->type);
        $this->assertTrue($def->required);
        $this->assertFalse($def->is_active);

        // An inactive definition does not land on the entity forms.
        $this->actAsMember($owner, $tenant)->get('/products?create=1')->assertOk()
            ->assertDontSee('name="custom_fields[razmery]"', false);

        $this->actAsMember($owner, $tenant)
            ->delete("/settings/fields/{$def->id}")
            ->assertRedirect(route('settings.edit'));
        $this->assertSame(0, CustomFieldDef::query()->where('tenant_id', $tenant->id)->where('key', 'razmery')->count());
    }

    public function test_definition_of_another_workspace_is_not_reachable(): void
    {
        [$ownerA, $tenantA] = $this->createWorkspace();
        [$ownerB, $tenantB] = $this->createWorkspace();

        $def = CustomFieldDef::factory()->create([
            'tenant_id' => $tenantA->id, 'entity' => 'client', 'key' => 'inn', 'label' => 'ИНН',
        ]);

        $this->actAsMember($ownerB, $tenantB)
            ->patch("/settings/fields/{$def->id}", ['label' => 'Взломано', 'type' => 'text'])
            ->assertNotFound();
        $this->actAsMember($ownerB, $tenantB)->delete("/settings/fields/{$def->id}")->assertNotFound();

        $this->assertSame('ИНН', $def->fresh()->label);
    }

    public function test_required_client_field_is_validated_and_saved(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        CustomFieldDef::factory()->create([
            'tenant_id' => $tenant->id,
            'entity' => 'client',
            'key' => 'inn',
            'label' => 'ИНН',
            'type' => 'text',
            'required' => true,
            'position' => 1,
        ]);

        // The form of the clients shows the field.
        $this->actAsMember($owner, $tenant)->get('/clients')->assertOk()
            ->assertSee('name="custom_fields[inn]"', false);

        $this->actAsMember($owner, $tenant)
            ->post('/clients', ['name' => 'Иван Петров'])
            ->assertSessionHasErrors('custom_fields.inn');

        $this->actAsMember($owner, $tenant)
            ->post('/clients', ['name' => 'Иван Петров', 'custom_fields' => ['inn' => '7701234567']])
            ->assertSessionHasNoErrors();

        $client = Client::query()->where('tenant_id', $tenant->id)->sole();
        $this->assertSame('7701234567', $client->custom_fields['inn']);

        // The JSON API returns the values as they are stored.
        $this->actAsMember($owner, $tenant)->getJson('/clients')
            ->assertOk()
            ->assertJsonPath('data.0.custom_fields.inn', '7701234567');
    }

    public function test_product_and_order_custom_fields_are_saved(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        CustomFieldDef::factory()->create([
            'tenant_id' => $tenant->id, 'entity' => 'product', 'key' => 'coating', 'label' => 'Покрытие',
        ]);
        CustomFieldDef::factory()->create([
            'tenant_id' => $tenant->id, 'entity' => 'order', 'key' => 'mounting', 'label' => 'Монтаж', 'type' => 'select',
            'options' => ['Нужен', 'Не нужен'], 'position' => 1,
        ]);

        // The form of the product shows its fields.
        $this->actAsMember($owner, $tenant)->get('/products?create=1')->assertOk()
            ->assertSee('name="custom_fields[coating]"', false);

        $this->actAsMember($owner, $tenant)
            ->post('/products', ['name' => 'Стол', 'custom_fields' => ['coating' => 'Порошок']])
            ->assertSessionHasNoErrors();

        $product = Product::query()->where('tenant_id', $tenant->id)->sole();
        $this->assertSame('Порошок', $product->custom_fields['coating']);

        // The field of the order form and the value on the created order.
        $this->actAsMember($owner, $tenant)->get('/orders')->assertOk()
            ->assertSee('name="custom_fields[mounting]"', false);

        $client = Client::factory()->create(['tenant_id' => $tenant->id]);
        $this->actAsMember($owner, $tenant)
            ->post('/orders', [
                'client_id' => $client->id,
                'items' => [['product_id' => $product->id, 'qty' => 1]],
                'custom_fields' => ['mounting' => 'Нужен'],
            ])
            ->assertSessionHasNoErrors();

        $order = Order::query()->where('tenant_id', $tenant->id)->sole();
        $this->assertSame('Нужен', $order->custom_fields['mounting']);
    }

    public function test_asset_select_and_the_object_of_the_order_card(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $client = Client::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Иван Петров']);
        [$product] = $this->createPricedProduct($tenant);

        // Without assets there is no select at all (a metalworking shop).
        $this->actAsMember($owner, $tenant)->get('/orders')->assertOk()
            ->assertDontSee('name="asset_id"', false);

        $asset = Asset::factory()->vehicle($client)->create(['tenant_id' => $tenant->id, 'title' => 'Toyota Camry']);

        $this->actAsMember($owner, $tenant)->get('/orders')->assertOk()
            ->assertSee('name="asset_id"', false)
            ->assertSee('Toyota Camry');

        $this->actAsMember($owner, $tenant)
            ->post('/orders', [
                'client_id' => $client->id,
                'asset_id' => $asset->id,
                'items' => [['product_id' => $product->id, 'qty' => 1]],
            ])
            ->assertSessionHasNoErrors();

        $order = Order::query()->where('tenant_id', $tenant->id)->sole();
        $this->assertSame($asset->id, $order->asset_id);

        // The card shows the object (spec §4.3).
        $this->actAsMember($owner, $tenant)->get("/orders/{$order->id}")->assertOk()
            ->assertSee('Объект: Toyota Camry');

        // The asset of another workspace does not pass the validation.
        [, $tenantB] = $this->createWorkspace();
        $foreign = Asset::factory()->create(['tenant_id' => $tenantB->id]);

        $this->actAsMember($owner, $tenant)
            ->post('/orders', [
                'client_id' => $client->id,
                'asset_id' => $foreign->id,
                'items' => [['product_id' => $product->id, 'qty' => 1]],
            ])
            ->assertSessionHasErrors('asset_id');
    }
}
