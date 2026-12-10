<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\CustomFieldDef;
use App\Models\Tenant;
use App\Services\LimitService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The workspace settings screen (spec §8.7): the calculation settings and the
 * terminology dictionary in `tenants.settings` (merged — the keys outside the
 * form stay untouched), the custom field definitions (spec §4.4). The whole
 * screen follows the single right `settings.manage`.
 */
class SettingsController extends Controller
{
    use ResolvesWorkspace;

    /** The keys of the terminology dictionary (spec §4.4). */
    protected const TERM_KEYS = ['product', 'order', 'composition', 'work', 'asset'];

    public function __construct(protected TenantContext $context) {}

    public function edit(Request $request): View
    {
        $tenant = $this->requireTenant();

        $fieldDefs = $tenant->customFieldDefs()->orderBy('position')->orderBy('id')->get();
        $editId = $request->integer('field');
        $limits = app(LimitService::class);

        return view('settings.index', [
            'tenant' => $tenant,
            // The order of the fields follows the positions (spec §4.4);
            // the drag-n-drop is not made — the order of creation.
            'fieldDefs' => $fieldDefs,
            // ?field=ID opens the editor of one definition.
            'editingField' => $editId > 0 ? $fieldDefs->firstWhere('id', $editId) : null,
            // The tariff (spec §10): the rows of the config and the current
            // consumption against the limits of the current tariff.
            'plans' => config('tariffs.plans'),
            'usageUsers' => $limits->usage($tenant, LimitService::USERS),
            'usageOrders' => $limits->usage($tenant, LimitService::ORDERS_PER_MONTH),
        ]);
    }

    /**
     * The calculation settings (spec §8.7): the rate of an hour and the
     * rounding step come in rubles and go into kopecks, the percentages and
     * the way of accounting the prices as they are. The rate does not touch
     * the existing operations (DECISIONS) — nothing is recalculated here.
     */
    public function update(Request $request): RedirectResponse
    {
        $tenant = $this->requireTenant();

        $data = $request->validate([
            'hourly_rate' => ['required', 'integer', 'min:0'],
            'overhead_percent' => ['required', 'numeric', 'min:0', 'max:999.99'],
            'default_markup_percent' => ['required', 'numeric', 'min:0', 'max:999.99'],
            'low_margin_threshold_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'rounding_step' => ['required', 'integer', 'min:0'],
            // The threshold of the price alert is wired in stage 8 (Telegram);
            // an empty field switches the alert off.
            'price_alert_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // Only «по текущей цене закупки» is implemented (criterion 20);
            // the select is kept for the future strategies.
            'costing_method' => ['required', 'in:current'],
        ]);

        $settings = $tenant->settings ?? [];

        $settings += [
            'hourly_rate' => (int) $data['hourly_rate'],
            'overhead_percent' => (float) $data['overhead_percent'],
            'default_markup_percent' => (float) $data['default_markup_percent'],
            'low_margin_threshold_percent' => (float) $data['low_margin_threshold_percent'],
            'rounding_step' => (int) $data['rounding_step'],
            'costing_method' => $data['costing_method'],
        ];

        if (isset($data['price_alert_percent']) && $data['price_alert_percent'] !== '') {
            $settings['price_alert_percent'] = (float) $data['price_alert_percent'];
        } else {
            unset($settings['price_alert_percent']);
        }

        $tenant->update(['settings' => $settings]);

        return redirect()->route('settings.edit')->with('success', __('Настройки расчёта сохранены.'));
    }

    /**
     * The tariff of the workspace (spec §10): the key of `config/tariffs.php`.
     * The payment is not made yet (the open question 14.5) — the owner
     * switches the tariff by hand, the limits come from the config.
     */
    public function updateTariff(Request $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $data = $request->validate([
            'plan' => ['required', 'in:'.implode(',', array_keys(config('tariffs.plans')))],
        ]);

        $tenant->update(['plan' => $data['plan']]);

        if ($request->wantsJson()) {
            return response()->json(['data' => ['plan' => $tenant->plan]]);
        }

        return redirect()->route('settings.edit')->with('success', __('Тариф сохранён.'));
    }

    /**
     * The terminology dictionary (spec §4.4): a filled field writes the word,
     * an empty one resets it — the entry leaves the dictionary and the
     * screens fall back to the default of the industry.
     */
    public function updateTerminology(Request $request): RedirectResponse
    {
        $tenant = $this->requireTenant();

        $rules = [];

        foreach (self::TERM_KEYS as $key) {
            $rules['term_'.$key] = ['nullable', 'string', 'max:50'];
        }

        $data = $request->validate($rules);

        $settings = $tenant->settings ?? [];
        $terminology = $settings['terminology'] ?? [];

        foreach (self::TERM_KEYS as $key) {
            $name = trim((string) ($data['term_'.$key] ?? ''));

            if ($name !== '') {
                $terminology[$key] = $name;
            } else {
                unset($terminology[$key]);
            }
        }

        $settings['terminology'] = $terminology;

        $tenant->update(['settings' => $settings]);

        return redirect()->route('settings.edit')->with('success', __('Терминология сохранена.'));
    }

    /**
     * A new definition of a custom field: the key is generated from the label
     * on the server, the user never enters it (spec §4.4).
     */
    public function storeField(Request $request): RedirectResponse
    {
        $tenant = $this->requireTenant();

        $data = $this->validateField($request);

        $tenant->customFieldDefs()->create([
            'entity' => $data['entity'],
            'key' => $this->uniqueKey($tenant, $data['entity'], $data['label']),
            'label' => $data['label'],
            'type' => $data['type'],
            'options' => $this->options($data),
            'required' => $request->boolean('required'),
            // The position is the order of creation; no drag-n-drop.
            'position' => (int) $tenant->customFieldDefs()->max('position') + 1,
            'is_active' => true,
        ]);

        return redirect()->route('settings.edit')->with('success', __('Поле «:label» добавлено.', ['label' => $data['label']]));
    }

    /**
     * The entity and the key of a definition do not change — they are the
     * address of the values in `custom_fields` of the records.
     */
    public function updateField(Request $request, CustomFieldDef $field): RedirectResponse
    {
        $this->requireTenant();

        $data = $this->validateField($request, forCreation: false);

        $field->update([
            'label' => $data['label'],
            'type' => $data['type'],
            'options' => $this->options($data),
            'required' => $request->boolean('required'),
            'is_active' => $request->boolean('is_active'),
        ]);

        return redirect()->route('settings.edit')->with('success', __('Поле «:label» сохранено.', ['label' => $field->label]));
    }

    public function destroyField(Request $request, CustomFieldDef $field): RedirectResponse
    {
        $this->requireTenant();

        // The values in the records stay — the definition only stops showing them.
        $field->delete();

        return redirect()->route('settings.edit')->with('success', __('Поле «:label» удалено.', ['label' => $field->label]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function validateField(Request $request, bool $forCreation = true): array
    {
        $rules = [
            'label' => ['required', 'string', 'max:100'],
            'type' => ['required', 'in:'.implode(',', [
                CustomFieldDef::TYPE_TEXT,
                CustomFieldDef::TYPE_NUMBER,
                CustomFieldDef::TYPE_SELECT,
                CustomFieldDef::TYPE_DATE,
                CustomFieldDef::TYPE_BOOL,
            ])],
            // Only the select has the options «через запятую».
            'options' => [
                'nullable',
                'required_if:type,'.CustomFieldDef::TYPE_SELECT,
                'string',
                'max:2000',
            ],
            'required' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ];

        if ($forCreation) {
            $rules = ['entity' => ['required', 'in:'.implode(',', [
                CustomFieldDef::ENTITY_CLIENT,
                CustomFieldDef::ENTITY_ASSET,
                CustomFieldDef::ENTITY_PRODUCT,
                CustomFieldDef::ENTITY_ORDER,
                CustomFieldDef::ENTITY_MATERIAL,
            ])]] + $rules;
        }

        return $request->validate($rules);
    }

    /**
     * The options of a select: «через запятую» → a list; the other types
     * have no options. A select with an empty list is an error.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>|null
     */
    protected function options(array $data): ?array
    {
        if (($data['type'] ?? null) !== CustomFieldDef::TYPE_SELECT) {
            return null;
        }

        $options = array_values(array_filter(
            array_map('trim', explode(',', (string) ($data['options'] ?? ''))),
            fn (string $option) => $option !== '',
        ));

        if ($options === []) {
            throw ValidationException::withMessages([
                'options' => __('Укажите варианты через запятую.'),
            ]);
        }

        return $options;
    }

    /**
     * The key from the label (transliteration), unique inside the entity of
     * the workspace: «Размеры» → razmery, the second «Размеры» → razmery-2.
     */
    protected function uniqueKey(Tenant $tenant, string $entity, string $label): string
    {
        $base = Str::slug($label) ?: 'pole';
        $key = $base;
        $attempt = 2;

        while ($tenant->customFieldDefs()->where('entity', $entity)->where('key', $key)->exists()) {
            $key = $base.'-'.$attempt++;
        }

        return $key;
    }
}
