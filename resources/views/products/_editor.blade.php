@php
    // $product — представленное изделие (та же структура, что в JSON products.index) или null при создании.
    // $materials/$operations — справочники для состава; $defaultMarkup — наценка по умолчанию мастерской;
    // $lowMarginThreshold — порог подсветки маржи (спека §5, правило 4); $canSeeCost/$canSeeProfit — права.
    // Часов работы как отдельного поля больше нет (дополнение №1 §1.4) — это строка операции «Работа»,
    // которую пользователь добавляет сам.
    $isCreate = $product === null;
    // Понятия отрасли (спека §4.4): «изделие» и «работа» называются по словарю мастерской.
    $productTerm = term('product', 'Изделие');
    $workTerm = term('work', 'Работа');
    // Свои поля изделия (спека §4.4) и их сохранённые значения.
    $fieldDefs ??= collect();
    $customValues = $product['custom_fields'] ?? [];

    // Строки состава: старый ввод при ошибке валидации, иначе состав изделия, иначе одна пустая строка.
    $oldMaterials = old('materials');
    $oldOperations = old('operations');

    $rowsInit = is_array($oldMaterials) && $oldMaterials !== []
        ? array_values(array_map(fn ($row, $i) => [
            'uid' => $i + 1,
            'material_id' => $row['material_id'] ?? '',
            'qty' => $row['qty'] ?? 1,
        ], $oldMaterials, array_keys($oldMaterials)))
        : ($isCreate
            ? [['uid' => 1, 'material_id' => '', 'qty' => 1]]
            : array_values(array_map(fn ($row, $i) => [
                'uid' => $i + 1,
                'material_id' => $row['material_id'],
                'qty' => $row['qty'],
            ], $product['materials'], array_keys($product['materials']))));

    $opRowsInit = is_array($oldOperations) && $oldOperations !== []
        ? array_values(array_map(fn ($row, $i) => [
            'uid' => $i + 1,
            'operation_id' => $row['operation_id'] ?? '',
            'qty' => $row['qty'] ?? 1,
        ], $oldOperations, array_keys($oldOperations)))
        : ($isCreate
            ? [['uid' => 1, 'operation_id' => '', 'qty' => 1]]
            : array_values(array_map(fn ($row, $i) => [
                'uid' => $i + 1,
                'operation_id' => $row['operation_id'],
                'qty' => $row['qty'],
            ], $product['operations'], array_keys($product['operations']))));

    $priceModeInit = old('price_mode', $product['price_mode'] ?? 'auto');
    // Фиксированная цена вводится в рублях и уходит в форму копейками (спека §4).
    $fixedPriceRub = old('fixed_price') !== null ? ((int) old('fixed_price')) / 100 : (($product['fixed_price'] ?? 0) / 100);
    $markupInit = old('markup_percent') ?? ($isCreate ? $defaultMarkup : ($product['markup_percent'] ?? $defaultMarkup));
    $descOpen = old('description') !== null || (! $isCreate && $product['description'] !== null);
@endphp

<div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg"
     x-data="{
        rows: @js($rowsInit),
        opRows: @js($opRowsInit),
        seq: {{ count($rowsInit) + count($opRowsInit) }},
        priceMode: @js($priceModeInit),
        fixedRub: @js((float) $fixedPriceRub),
        markup: @js((float) $markupInit),
        descOpen: @js($descOpen),
        photoPreview: null,
        calc: null,
        busy: false,
        money(kopecks) {
            return kopecks == null
                ? '—'
                : (kopecks / 100).toLocaleString('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ₽';
        },
        // Пересчёт без сохранения (спека §8.2, критерий 11.3): черновик из строк материалов
        // и операций и ползунка наценки.
        recalc() {
            this.busy = true;
            fetch('{{ route('products.calculate') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                },
                body: JSON.stringify({
                    markup: Number(this.markup) || 0,
                    materials: this.rows
                        .filter((row) => row.material_id !== '' && Number(row.qty) > 0)
                        .map((row) => ({ material_id: row.material_id, qty: Number(row.qty) })),
                    operations: this.opRows
                        .filter((row) => row.operation_id !== '' && Number(row.qty) > 0)
                        .map((row) => ({ operation_id: row.operation_id, qty: Number(row.qty) })),
                }),
            })
                .then((response) => response.json())
                .then((data) => { this.calc = data.data; })
                .catch(() => {})
                .finally(() => { this.busy = false; });
        },
        addRow(rowsKey) {
            this[rowsKey].push({ uid: ++this.seq, material_id: '', operation_id: '', qty: 1 });
            this.recalc();
        },
        removeRow(rowsKey, index) {
            this[rowsKey].splice(index, 1);
            this.recalc();
        },
        get lowMargin() {
            return this.calc != null && this.calc.margin != null
                && this.calc.margin * 100 < @js($lowMarginThreshold);
        },
     }"
     x-init="recalc()">
    <div class="flex items-start justify-between gap-3">
        <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">
            {{ $isCreate ? __('Новое').' '.mb_lcfirst($productTerm) : $product['name'] }}
        </h3>

        @if (! $isCreate)
            <a href="{{ route('products.index') }}"
               class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300 underline">
                {{ __('Закрыть') }}
            </a>
        @endif
    </div>

    <form method="POST" action="{{ $isCreate ? route('products.store') : route('products.update', $product['id']) }}"
          enctype="multipart/form-data" class="mt-4">
        @csrf
        @unless ($isCreate)
            @method('PATCH')
        @endunless

        <div class="grid gap-6 lg:grid-cols-2">
            <div class="space-y-4">
                <div>
                    <x-input-label for="product-name" :value="__('Название')" />
                    <x-text-input id="product-name" name="name" class="block mt-1 w-full"
                                  :value="old('name', $product['name'] ?? '')" required autofocus autocomplete="off" />
                    <x-input-error :messages="$errors->get('name')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="product-photo" :value="__('Фото')" />
                    <div class="mt-1 flex items-center gap-3">
                        <img x-show="photoPreview" :src="photoPreview" x-cloak alt=""
                             class="h-16 w-16 shrink-0 rounded-md border border-gray-300 dark:border-gray-700 object-cover" />

                        @if (! $isCreate && $product['photo_url'])
                            <img x-show="! photoPreview" src="{{ $product['photo_url'] }}" alt="{{ $product['name'] }}"
                                 class="h-16 w-16 shrink-0 rounded-md border border-gray-200 dark:border-gray-700 object-cover" />
                        @else
                            <div x-show="! photoPreview"
                                 class="flex h-16 w-16 shrink-0 items-center justify-center rounded-md border border-dashed border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-900 text-gray-400">
                                <x-nav-icon name="products" class="h-5 w-5" />
                            </div>
                        @endif

                        <input id="product-photo" type="file" name="photo" accept="image/png,image/jpeg,image/webp"
                               @change="photoPreview = $event.target.files[0] ? URL.createObjectURL($event.target.files[0]) : null"
                               class="block w-full text-sm text-gray-500 dark:text-gray-400 file:mr-3 file:rounded-md file:border-0 file:bg-gray-100 dark:file:bg-gray-700 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-gray-700 dark:file:text-gray-200 hover:file:bg-gray-200 dark:hover:file:bg-gray-600" />
                    </div>
                    <x-input-error :messages="$errors->get('photo')" class="mt-2" />
                </div>

                <div>
                    <button type="button" @click="descOpen = ! descOpen"
                            class="flex items-center gap-1 text-sm font-medium text-gray-600 dark:text-gray-300 hover:text-gray-800 dark:hover:text-gray-100">
                        {{ __('Описание') }}
                        <svg :class="descOpen ? 'rotate-180' : ''" class="h-4 w-4 transition-transform" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                        </svg>
                    </button>

                    <div x-show="descOpen" x-cloak class="mt-2">
                        <textarea id="product-description" name="description" rows="3"
                                  class="block w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm">{{ old('description', $product['description'] ?? '') }}</textarea>
                        <x-input-error :messages="$errors->get('description')" class="mt-2" />
                    </div>
                </div>

                {{-- Свои поля изделия (спека §4.4) --}}
                @if ($fieldDefs->isNotEmpty())
                    <div class="border-t border-gray-100 dark:border-gray-700 pt-4">
                        <h4 class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Свои поля') }}</h4>
                        <div class="mt-3">
                            <x-custom-field-inputs :defs="$fieldDefs" :values="$customValues" />
                        </div>
                    </div>
                @endif
            </div>

            <div class="space-y-4">
                <div>
                    <h4 class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Материалы') }}</h4>

                    <div class="mt-2 space-y-2">
                        <template x-for="(row, index) in rows" :key="row.uid">
                            <div class="flex items-center gap-2">
                                <select :name="`materials[${index}][material_id]`" x-model="row.material_id" @change="recalc()"
                                        class="min-w-0 flex-1 border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm">
                                    <option value="">{{ __('Выберите материал') }}</option>
                                    @foreach ($materials as $option)
                                        <option value="{{ $option->id }}">{{ $option->name }} ({{ $option->unit }})</option>
                                    @endforeach
                                </select>

                                <input type="number" :name="`materials[${index}][qty]`" min="0" step="0.001"
                                       x-model.number="row.qty" @input.debounce.300ms="recalc()" title="Количество"
                                       class="w-24 shrink-0 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 shadow-sm" />

                                <button type="button" @click="removeRow('rows', index)" title="Убрать строку"
                                        class="shrink-0 text-gray-400 hover:text-red-600 dark:hover:text-red-400">×</button>
                            </div>
                        </template>
                    </div>

                    <button type="button" @click="addRow('rows')"
                            class="mt-3 text-sm font-medium text-indigo-600 dark:text-indigo-400 hover:text-indigo-500 dark:hover:text-indigo-300">
                        + {{ __('Добавить материал') }}
                    </button>
                    <x-input-error :messages="$errors->get('materials')" class="mt-2" />
                </div>

                <div>
                    <h4 class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Операции') }}</h4>

                    <div class="mt-2 space-y-2">
                        <template x-for="(row, index) in opRows" :key="row.uid">
                            <div class="flex items-center gap-2">
                                <select :name="`operations[${index}][operation_id]`" x-model="row.operation_id" @change="recalc()"
                                        class="min-w-0 flex-1 border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm">
                                    <option value="">{{ __('Выберите операцию') }}</option>
                                    @foreach ($operations as $option)
                                        <option value="{{ $option->id }}">{{ $option->name }} ({{ $option->unit }})</option>
                                    @endforeach
                                </select>

                                <input type="number" :name="`operations[${index}][qty]`" min="0" step="0.001"
                                       x-model.number="row.qty" @input.debounce.300ms="recalc()" title="Количество"
                                       class="w-24 shrink-0 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 shadow-sm" />

                                <button type="button" @click="removeRow('opRows', index)" title="Убрать строку"
                                        class="shrink-0 text-gray-400 hover:text-red-600 dark:hover:text-red-400">×</button>
                            </div>
                        </template>
                    </div>

                    <button type="button" @click="addRow('opRows')"
                            class="mt-3 text-sm font-medium text-indigo-600 dark:text-indigo-400 hover:text-indigo-500 dark:hover:text-indigo-300">
                        + {{ __('Добавить операцию') }}
                    </button>
                    <p class="mt-1 text-xs text-gray-400 dark:text-gray-500">
                        {{ __('Часы работы — операция «:work», цена по умолчанию равна ставке часа мастерской.', ['work' => $workTerm]) }}
                    </p>
                    <x-input-error :messages="$errors->get('operations')" class="mt-2" />
                </div>

                <div class="rounded-lg border border-gray-200 dark:border-gray-700 p-4">
                    <div class="flex flex-wrap items-center gap-4">
                        <span class="text-sm font-medium text-gray-600 dark:text-gray-300">{{ __('Цена') }}</span>

                        <label class="flex items-center gap-1.5 text-sm text-gray-600 dark:text-gray-300">
                            <input type="radio" name="price_mode" value="auto" x-model="priceMode" @change="recalc()"
                                   class="text-indigo-600 focus:ring-indigo-500 dark:bg-gray-900" />
                            {{ __('по наценке') }}
                        </label>

                        <label class="flex items-center gap-1.5 text-sm text-gray-600 dark:text-gray-300">
                            <input type="radio" name="price_mode" value="fixed" x-model="priceMode" @change="recalc()"
                                   class="text-indigo-600 focus:ring-indigo-500 dark:bg-gray-900" />
                            {{ __('фиксированная') }}
                        </label>
                    </div>

                    <div x-show="priceMode === 'auto'" x-cloak class="mt-3">
                        <div class="flex items-center justify-between gap-3">
                            <x-input-label for="product-markup" :value="__('Наценка')" />
                            <span class="text-sm font-semibold text-gray-900 dark:text-gray-100" x-text="markup + ' %'">{{ rtrim(rtrim(number_format((float) $markupInit, 1, '.', ''), '0'), '.') }} %</span>
                        </div>

                        <input id="product-markup" type="range" name="markup_percent" min="0" max="100" step="1"
                               x-model.number="markup" @input.debounce.100ms="recalc()" @change="recalc()"
                               class="mt-2 w-full accent-indigo-600" />
                        <x-input-error :messages="$errors->get('markup_percent')" class="mt-2" />
                    </div>

                    <div x-show="priceMode === 'fixed'" x-cloak class="mt-3">
                        <x-input-label for="product-fixed-price" :value="__('Фиксированная цена, ₽')" />
                        <x-text-input id="product-fixed-price" type="number" min="0" step="0.01"
                                      x-model.number="fixedRub" class="block mt-1 w-40" />
                        {{-- в БД цена хранится копейками --}}
                        <input type="hidden" name="fixed_price" :value="Math.round((Number(fixedRub) || 0) * 100)">
                        <x-input-error :messages="$errors->get('fixed_price')" class="mt-2" />
                    </div>

                    <dl class="mt-4 space-y-2 text-sm">
                        @if ($canSeeCost)
                            <div class="flex items-center justify-between" x-show="calc && 'cost' in calc" x-cloak>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Себестоимость') }}</dt>
                                <dd class="text-gray-800 dark:text-gray-200" x-text="money(calc && 'cost' in calc ? calc.cost : null)">—</dd>
                            </div>
                        @endif

                        <div class="flex items-center justify-between" x-show="priceMode === 'auto'">
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Рекомендуемая') }}</dt>
                            <dd class="text-lg font-semibold"
                                :class="lowMargin ? 'text-amber-700 dark:text-amber-300' : 'text-gray-900 dark:text-gray-100'"
                                x-text="money(calc ? calc.price : null)">{{ isset($product['price']) ? $money($product['price']) : '—' }}</dd>
                        </div>

                        @if ($canSeeProfit)
                            <div class="flex items-center justify-between" x-show="calc && 'profit' in calc" x-cloak>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Прибыль') }}</dt>
                                <dd class="text-gray-800 dark:text-gray-200" x-text="money(calc && 'profit' in calc ? calc.profit : null)">—</dd>
                            </div>

                            <div class="flex items-center justify-between" x-show="calc && 'margin' in calc" x-cloak>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Маржа') }}</dt>
                                <dd class="text-gray-800 dark:text-gray-200"
                                    x-text="calc && calc.margin != null ? (calc.margin * 100).toFixed(1) + ' %' : '—'">—</dd>
                            </div>
                        @endif
                    </dl>

                    <p class="mt-2 text-xs font-medium text-amber-700 dark:text-amber-300" x-show="lowMargin" x-cloak>
                        {{ __('Маржа ниже порога :n %', ['n' => $lowMarginThreshold]) }}
                    </p>

                    <p class="mt-1 text-xs text-gray-400 dark:text-gray-500" x-show="busy" x-cloak>
                        {{ __('Пересчитываем…') }}
                    </p>
                </div>
            </div>
        </div>

        <div class="mt-6 flex flex-wrap items-center gap-3">
            <x-primary-button>{{ $isCreate ? __('Создать').' '.mb_lcfirst($productTerm) : __('Сохранить') }}</x-primary-button>
            @if ($isCreate)
                <a href="{{ route('products.index') }}"
                   class="inline-flex items-center px-4 py-2 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-500 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-300 uppercase tracking-widest shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700 transition ease-in-out duration-150">
                    {{ __('Отмена') }}
                </a>
            @endif
        </div>
    </form>
</div>
