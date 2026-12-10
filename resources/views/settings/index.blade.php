<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Настройки') }}
        </h2>
    </x-slot>

    @php
        // $tenant — мастерская, $fieldDefs — свои поля (спека §4.4) в порядке позиций.
        // Деньги в копейках (спека §4): ставка часа и шаг округления вводятся в рублях.
        $settings = $tenant->settings ?? [];
        $calc = fn (string $key, float|int $default) => old($key) ?? ($settings[$key] ?? $default);
        // Старый ввод приходит копейками — показываем рубли.
        $oldRub = fn (string $key, int $kopecks) => old($key) !== null
            ? ((int) old($key)) / 100
            : ($settings[$key] ?? $kopecks) / 100;
        // Человеческое имя сущности: терминология применяется к «своим» понятиям (спека §4.4).
        $entityLabels = [
            \App\Models\CustomFieldDef::ENTITY_CLIENT => __('Клиент'),
            \App\Models\CustomFieldDef::ENTITY_ASSET => term('asset', 'Объект'),
            \App\Models\CustomFieldDef::ENTITY_PRODUCT => term('product', 'Изделие'),
            \App\Models\CustomFieldDef::ENTITY_ORDER => term('order', 'Заказ'),
            \App\Models\CustomFieldDef::ENTITY_MATERIAL => __('Материал'),
        ];
        // Дефолты словаря (спека §7): плейсхолдер поля терминологии.
        $termDefaults = [
            'product' => 'Изделие',
            'order' => 'Заказ',
            'composition' => 'Состав',
            'work' => 'Работа',
            'asset' => 'Объект обслуживания',
        ];
        $selectClass = 'block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm';
        $linkButtonClass = 'inline-flex items-center px-4 py-2 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-500 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-300 uppercase tracking-widest shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150';
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ session('success') }}
                </div>
            @endif

            @if ($errors->any())
                <div class="p-4 bg-red-100 dark:bg-red-900 text-red-800 dark:text-red-200 rounded-lg">
                    {{ $errors->first() }}
                </div>
            @endif

            {{-- Блок «Расчёт» (спека §8.7): рубли уходят в копейки через скрытые поля --}}
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Расчёт') }}</h3>

                <form method="POST" action="{{ route('settings.update') }}"
                      class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3 sm:items-start"
                      x-data="{
                        rateRub: @js($oldRub('hourly_rate', \App\Support\TenantSettings::DEFAULT_HOURLY_RATE)),
                        stepRub: @js($oldRub('rounding_step', \App\Support\TenantSettings::DEFAULT_ROUNDING_STEP)),
                     }">
                    @csrf
                    @method('PATCH')

                    <div>
                        <x-input-label for="setting-hourly-rate" :value="__('Ставка часа, ₽')" />
                        <x-text-input id="setting-hourly-rate" type="number" min="0" step="0.01"
                                      x-model.number="rateRub" class="block mt-1 w-full" />
                        {{-- в БД деньги хранятся копейками --}}
                        <input type="hidden" name="hourly_rate" :value="Math.round((Number(rateRub) || 0) * 100)">
                        <x-input-error :messages="$errors->get('hourly_rate')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="setting-overhead" :value="__('Накладные расходы, %')" />
                        <x-text-input id="setting-overhead" name="overhead_percent" type="number" min="0" step="0.1"
                                      class="block mt-1 w-full" :value="$calc('overhead_percent', \App\Support\TenantSettings::DEFAULT_OVERHEAD_PERCENT)" />
                        <x-input-error :messages="$errors->get('overhead_percent')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="setting-markup" :value="__('Наценка по умолчанию, %')" />
                        <x-text-input id="setting-markup" name="default_markup_percent" type="number" min="0" step="0.1"
                                      class="block mt-1 w-full" :value="$calc('default_markup_percent', \App\Support\TenantSettings::DEFAULT_MARKUP_PERCENT)" />
                        <x-input-error :messages="$errors->get('default_markup_percent')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="setting-margin" :value="__('Порог маржи, %')" />
                        <x-text-input id="setting-margin" name="low_margin_threshold_percent" type="number" min="0" step="0.1"
                                      class="block mt-1 w-full" :value="$calc('low_margin_threshold_percent', \App\Support\TenantSettings::DEFAULT_LOW_MARGIN_THRESHOLD_PERCENT)" />
                        <x-input-error :messages="$errors->get('low_margin_threshold_percent')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="setting-rounding" :value="__('Шаг округления цены, ₽')" />
                        <x-text-input id="setting-rounding" type="number" min="0" step="1"
                                      x-model.number="stepRub" class="block mt-1 w-full" />
                        <input type="hidden" name="rounding_step" :value="Math.round((Number(stepRub) || 0) * 100)">
                        <x-input-error :messages="$errors->get('rounding_step')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="setting-price-alert" :value="__('Порог предупреждения о ценах, %')" />
                        <x-text-input id="setting-price-alert" name="price_alert_percent" type="number" min="0" step="0.1"
                                      class="block mt-1 w-full" :value="old('price_alert_percent', $settings['price_alert_percent'] ?? '')" />
                        <x-input-error :messages="$errors->get('price_alert_percent')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="setting-costing" :value="__('Способ учёта цен')" />
                        <select id="setting-costing" name="costing_method" class="{{ $selectClass }}">
                            {{-- Пока один способ (критерий 20): списание по текущей цене закупки --}}
                            <option value="current" @selected(old('costing_method', 'current') === 'current')>
                                {{ __('По текущей цене закупки') }}
                            </option>
                        </select>
                    </div>

                    <div class="sm:col-span-2 lg:col-span-3">
                        <x-primary-button>{{ __('Сохранить расчёт') }}</x-primary-button>
                    </div>
                </form>
            </div>

            {{-- Блок «Терминология» (спека §4.4): словарь в tenants.settings; пустое поле — сброс на дефолт --}}
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Терминология') }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Как в вашей мастерской называются понятия. Пустое поле — название по умолчанию.') }}
                </p>

                <form method="POST" action="{{ route('settings.terminology') }}"
                      class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-5 sm:items-start">
                    @csrf
                    @method('PATCH')

                    @foreach ($termDefaults as $key => $default)
                        <div>
                            <x-input-label :for="'term-'.$key" :value="$default" />
                            <x-text-input :id="'term-'.$key" name="term_{{ $key }}" maxlength="50"
                                          class="block mt-1 w-full" :value="term($key, '')"
                                          :placeholder="$default" autocomplete="off" />
                            <x-input-error :messages="$errors->get('term_'.$key)" class="mt-2" />
                        </div>
                    @endforeach

                    <div class="sm:col-span-2 lg:col-span-5">
                        <x-primary-button>{{ __('Сохранить терминологию') }}</x-primary-button>
                    </div>
                </form>
            </div>

            {{-- Блок «Свои поля» (спека §4.4): определения сущностей, ключ генерируется из названия --}}
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Свои поля') }}</h3>

                @if ($editingField !== null)
                    {{-- Правка одного поля: сущность и ключ не меняются — это адрес значений в записях --}}
                    <div class="mt-4 border border-gray-200 dark:border-gray-700 rounded-lg p-4" x-data="{ type: @js($editingField->type) }">
                        <form method="POST" action="{{ route('settings.fields.update', $editingField) }}" class="space-y-4">
                            @csrf
                            @method('PATCH')

                            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 sm:items-start">
                                <div>
                                    <x-input-label for="edit-field-entity" :value="__('Сущность')" />
                                    <x-text-input id="edit-field-entity" class="block mt-1 w-full" :value="$entityLabels[$editingField->entity] ?? $editingField->entity" disabled />
                                </div>

                                <div>
                                    <x-input-label for="edit-field-label" :value="__('Название')" />
                                    <x-text-input id="edit-field-label" name="label" class="block mt-1 w-full"
                                                  :value="old('label', $editingField->label)" required autocomplete="off" />
                                    <x-input-error :messages="$errors->get('label')" class="mt-2" />
                                </div>

                                <div>
                                    <x-input-label for="edit-field-type" :value="__('Тип')" />
                                    <select id="edit-field-type" name="type" x-model="type" class="{{ $selectClass }}">
                                        @foreach (\App\Models\CustomFieldDef::TYPE_LABELS as $type => $label)
                                            <option value="{{ $type }}" @selected(old('type', $editingField->type) === $type)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                <div x-show="type === 'select'" x-cloak>
                                    <x-input-label for="edit-field-options" :value="__('Варианты (через запятую)')" />
                                    <x-text-input id="edit-field-options" name="options" class="block mt-1 w-full"
                                                  :value="old('options', implode(', ', $editingField->options ?? []))"
                                                  placeholder="Вариант 1, Вариант 2" autocomplete="off" />
                                    <x-input-error :messages="$errors->get('options')" class="mt-2" />
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-4">
                                <label class="flex items-center gap-1.5 text-sm text-gray-700 dark:text-gray-300">
                                    <input type="hidden" name="required" value="0">
                                    <input type="checkbox" name="required" value="1" @checked(old('required', $editingField->required))
                                           class="rounded border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-indigo-600 focus:ring-indigo-500" />
                                    {{ __('Обязательное') }}
                                </label>

                                <label class="flex items-center gap-1.5 text-sm text-gray-700 dark:text-gray-300">
                                    <input type="hidden" name="is_active" value="0">
                                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editingField->is_active))
                                           class="rounded border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-indigo-600 focus:ring-indigo-500" />
                                    {{ __('Активно') }}
                                </label>

                                <x-primary-button>{{ __('Сохранить') }}</x-primary-button>
                                <a href="{{ route('settings.edit') }}" class="{{ $linkButtonClass }}">{{ __('Закрыть') }}</a>
                            </div>
                        </form>
                    </div>
                @endif

                @if ($fieldDefs->isEmpty())
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Своих полей пока нет') }}</p>
                @else
                    <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($fieldDefs as $def)
                            <li class="flex flex-col gap-3 py-4 lg:flex-row lg:items-center lg:justify-between">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-indigo-100 text-indigo-800 dark:bg-indigo-900 dark:text-indigo-200">
                                            {{ $entityLabels[$def->entity] ?? $def->entity }}
                                        </span>

                                        <span class="font-medium text-gray-900 dark:text-gray-100">{{ $def->label }}</span>

                                        @if ($def->required)
                                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300">
                                                {{ __('обязательное') }}
                                            </span>
                                        @endif

                                        @unless ($def->is_active)
                                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200">
                                                {{ __('выключено') }}
                                            </span>
                                        @endunless
                                    </div>

                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        {{ \App\Models\CustomFieldDef::TYPE_LABELS[$def->type] ?? $def->type }}
                                        · {{ $def->key }}
                                        @if ($def->options)
                                            · {{ __('варианты') }}: {{ implode(', ', $def->options) }}
                                        @endif
                                    </div>
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    <a href="{{ $editingField?->id === $def->id ? route('settings.edit') : route('settings.edit', ['field' => $def->id]) }}"
                                       class="{{ $linkButtonClass }}">
                                        {{ $editingField?->id === $def->id ? __('Закрыть') : __('Изменить') }}
                                    </a>

                                    <form method="POST" action="{{ route('settings.fields.destroy', $def) }}"
                                          onsubmit="return confirm('{{ __('Удалить поле «:label»? Значения в записях останутся.', ['label' => $def->label]) }}')">
                                        @csrf
                                        @method('DELETE')
                                        <x-danger-button>{{ __('Удалить') }}</x-danger-button>
                                    </form>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif

                {{-- Форма создания: позиция — порядком создания, без drag-n-drop --}}
                <div class="mt-6 border-t border-gray-100 dark:border-gray-700 pt-4">
                    <h4 class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Добавить поле') }}</h4>

                    <form method="POST" action="{{ route('settings.fields.store') }}"
                          class="mt-3 grid gap-4 sm:grid-cols-2 lg:grid-cols-4 sm:items-start">
                        @csrf

                        <div>
                            <x-input-label for="field-entity" :value="__('Сущность')" />
                            <select id="field-entity" name="entity" class="{{ $selectClass }}">
                                @foreach ($entityLabels as $entity => $label)
                                    <option value="{{ $entity }}" @selected(old('entity') === $entity)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('entity')" class="mt-2" />
                        </div>

                        <div>
                            <x-input-label for="field-label" :value="__('Название')" />
                            <x-text-input id="field-label" name="label" class="block mt-1 w-full"
                                          :value="old('label')" required autocomplete="off" />
                            <x-input-error :messages="$errors->get('label')" class="mt-2" />
                        </div>

                        <div>
                            <x-input-label for="field-type" :value="__('Тип')" />
                            <select id="field-type" name="type" class="{{ $selectClass }}">
                                @foreach (\App\Models\CustomFieldDef::TYPE_LABELS as $type => $label)
                                    <option value="{{ $type }}" @selected(old('type', 'text') === $type)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('type')" class="mt-2" />
                        </div>

                        <div>
                            <x-input-label for="field-options" :value="__('Варианты (для списка)')" />
                            <x-text-input id="field-options" name="options" class="block mt-1 w-full"
                                          :value="old('options')" placeholder="Вариант 1, Вариант 2" autocomplete="off" />
                            <x-input-error :messages="$errors->get('options')" class="mt-2" />
                        </div>

                        <div class="flex flex-wrap items-center gap-4 sm:col-span-2 lg:col-span-4">
                            <label class="flex items-center gap-1.5 text-sm text-gray-700 dark:text-gray-300">
                                <input type="hidden" name="required" value="0">
                                <input type="checkbox" name="required" value="1" @checked(old('required'))
                                       class="rounded border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-indigo-600 focus:ring-indigo-500" />
                                {{ __('Обязательное') }}
                            </label>

                            <x-primary-button>{{ __('Добавить') }}</x-primary-button>
                        </div>
                    </form>
                </div>
            </div>

            {{-- Блок «Тариф» (спека §10): лимиты — строки config/tariffs.php, смена вручную (вопрос 14.5 открыт).
                 Переход на меньший тариф не блокируем: лимиты проверяются при действии (LimitService), не здесь. --}}
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Тариф') }}</h3>

                @php
                    // Потребление против лимитов текущего тарифа; null — «без лимита».
                    $currentPlan = $plans[$tenant->plan] ?? [];
                    $currentUsers = $currentPlan['max_users'] ?? null;
                    $currentOrders = $currentPlan['max_orders_per_month'] ?? null;
                    // «до 1 пользователя», «до 3 пользователей» — как в сообщениях LimitService.
                    $usersWord = fn (int $limit) => $limit % 10 === 1 && $limit % 100 !== 11 ? 'пользователя' : 'пользователей';
                    $planLimits = fn (array $plan) => collect([
                        array_key_exists('max_users', $plan) ? __('до :n :word', ['n' => $plan['max_users'], 'word' => $usersWord($plan['max_users'])]) : null,
                        // Лимит может быть null — «без лимита»: isset() тут не годится.
                        array_key_exists('max_orders_per_month', $plan)
                            ? ($plan['max_orders_per_month'] === null ? __('без лимита заказов') : __('до :n заказов в месяц', ['n' => $plan['max_orders_per_month']]))
                            : null,
                        ! empty($plan['allow_custom_roles']) ? __('свои роли') : null,
                    ])->filter()->implode(' · ');
                @endphp

                <div class="mt-3 grid gap-2 text-sm text-gray-700 dark:text-gray-300 sm:grid-cols-2">
                    <p>
                        {{ __('Пользователей: :used из :limit', ['used' => $usageUsers, 'limit' => $currentUsers ?? '—']) }}
                    </p>
                    <p>
                        @if ($currentOrders === null)
                            {{ __('Заказов в этом месяце: :used — без лимита', ['used' => $usageOrders]) }}
                        @else
                            {{ __('Заказов в этом месяце: :used из :limit', ['used' => $usageOrders, 'limit' => $currentOrders]) }}
                        @endif
                    </p>
                </div>

                <form method="POST" action="{{ route('settings.tariff') }}" class="mt-4">
                    @csrf
                    @method('PATCH')

                    <div class="grid gap-3 sm:grid-cols-3">
                        @foreach ($plans as $key => $plan)
                            <label class="flex cursor-pointer flex-col gap-1 rounded-lg border p-4 transition
                                          {{ old('plan', $tenant->plan) === $key
                                              ? 'border-indigo-500 bg-indigo-50 dark:bg-gray-900'
                                              : 'border-gray-200 dark:border-gray-700 hover:border-gray-300 dark:hover:border-gray-500' }}">
                                <span class="flex items-center gap-2">
                                    <input type="radio" name="plan" value="{{ $key }}" @checked(old('plan', $tenant->plan) === $key)
                                           class="text-indigo-600 focus:ring-indigo-500" />
                                    <span class="font-medium text-gray-900 dark:text-gray-100">{{ $plan['name'] }}</span>

                                    @if ($key === $tenant->plan)
                                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-indigo-100 text-indigo-800 dark:bg-indigo-900 dark:text-indigo-200">
                                            {{ __('текущий') }}
                                        </span>
                                    @endif
                                </span>

                                <span class="text-sm text-gray-700 dark:text-gray-300">{{ $plan['price'] }}</span>
                                <span class="text-xs text-gray-500 dark:text-gray-400">{{ $planLimits($plan) }}</span>
                            </label>
                        @endforeach
                    </div>

                    <x-input-error :messages="$errors->get('plan')" class="mt-2" />

                    <div class="mt-4">
                        <x-primary-button>{{ __('Сменить тариф') }}</x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
