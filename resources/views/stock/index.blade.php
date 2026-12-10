<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Склад') }}
        </h2>
    </x-slot>

    @php
        // Деньги хранятся в копейках (спека §4), количества — decimal(12,3).
        $money = fn ($kopecks) => number_format(((int) $kopecks) / 100, 2, ',', ' ') . ' ₽';
        $qty = fn ($value) => rtrim(rtrim(number_format((float) $value, 3, ',', ' '), '0'), ',');
        $lowIds = $low->pluck('id')->all();
        // Номенклатура правится только теми, кто видит закупочные цены: цена обязательна
        // на бэкенде, создать материал без неё нельзя.
        $nomenclature = $canEdit && $canSeeCost;
        // $editing — материал, открытый через ?edit=ID.
        // После ошибки валидации панель создания снова открыта, чтобы были видны ошибки и старый ввод.
        $creating = $editing === null && old('name') !== null && $errors->any();
        $linkButtonClass = 'inline-flex items-center px-4 py-2 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-500 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-300 uppercase tracking-widest shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150';
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6" x-data="{ creating: @js($creating), receiving: false }">
            @if (session('success'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ session('success') }}
                </div>
            @endif

            @if ($low->isNotEmpty())
                <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg border border-amber-200 dark:border-amber-700">
                    <h3 class="font-semibold text-lg text-amber-800 dark:text-amber-200">{{ __('Заканчивается') }}</h3>
                    <ul class="mt-3 space-y-1 text-sm text-amber-800 dark:text-amber-200">
                        @foreach ($low as $material)
                            <li>
                                {{ $material->name }} — {{ __('остаток') }} {{ $qty($material->stock_qty) }} {{ $material->unit }},
                                {{ __('минимум') }} {{ $qty($material->min_stock_qty) }} {{ $material->unit }}
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($canReceive)
                <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                    <div class="flex items-center justify-between gap-3">
                        <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Приход материала') }}</h3>

                        <x-primary-button type="button" x-show="! receiving" @click="receiving = true">
                            {{ __('Приход') }}
                        </x-primary-button>
                    </div>

                    <form method="POST" action="{{ route('stock.receive') }}"
                          class="mt-4 grid gap-4 sm:grid-cols-3 sm:items-start" x-show="receiving" x-cloak
                          x-data="{ priceRub: @js(old('unit_price') !== null && old('unit_price') !== '' ? ((int) old('unit_price')) / 100 : '') }">
                        @csrf

                        <div>
                            <x-input-label for="receive-material" :value="__('Материал')" />
                            <select id="receive-material" name="material_id"
                                    class="block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm">
                                <option value="">{{ __('Выберите материал') }}</option>
                                @foreach ($materials as $material)
                                    <option value="{{ $material->id }}" @selected(old('material_id') == $material->id)>
                                        {{ $material->name }} ({{ $material->unit }})
                                    </option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('material_id')" class="mt-2" />
                        </div>

                        <div>
                            <x-input-label for="receive-qty" :value="__('Количество')" />
                            <x-text-input id="receive-qty" name="qty" type="number" step="0.001" min="0.001"
                                          class="block mt-1 w-full" :value="old('qty')" />
                            <x-input-error :messages="$errors->get('qty')" class="mt-2" />
                        </div>

                        @if ($canSeeCost)
                            {{-- Цена за единицу приходит копейками, как и везде (спека §4, §5 правило 9);
                                 пустое поле уходит пустым — приход берёт цену справочника --}}
                            <div>
                                <x-input-label for="receive-price" :value="__('Цена за единицу, ₽')" />
                                <x-text-input id="receive-price" type="number" min="0" step="0.01"
                                              x-model.number="priceRub" class="block mt-1 w-full" />
                                <input type="hidden" name="unit_price"
                                       :value="Number(priceRub) > 0 ? Math.round(Number(priceRub) * 100) : ''">
                                <x-input-error :messages="$errors->get('unit_price')" class="mt-2" />
                            </div>

                            {{-- Скрытый ноль перед чекбоксом: без галочки уйдёт 0, с галочкой — 1 --}}
                            <input type="hidden" name="update_price" value="0">
                            <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <input type="checkbox" name="update_price" value="1" checked
                                       class="rounded border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-indigo-600 focus:ring-indigo-500">
                                {{ __('Обновить цену материала') }}
                            </label>
                        @endif

                        <div class="flex items-center gap-3 sm:mt-6">
                            <x-primary-button>{{ __('Оприходовать') }}</x-primary-button>
                            <x-secondary-button type="button" @click="receiving = false">{{ __('Отмена') }}</x-secondary-button>
                        </div>
                    </form>
                </div>
            @endif

            @php($import = session('import'))

            {{-- Импорт номенклатуры из файла (спека §9, критерий 11.2): создание материалов
                 с закупочными ценами — только тем, кому цены видны (паттерн прав материалов) --}}
            @if ($nomenclature)
                <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                    <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Импорт номенклатуры') }}</h3>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Столбцы: Наименование, Ед., Цена ₽, Остаток, Мин. остаток; первая строка — заголовок. Поддерживаются CSV и XLSX.') }}
                    </p>

                    @if ($import)
                        @if (($import['created'] ?? 0) > 0)
                            <div class="mt-3 p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                                {{ __('Создано материалов: :n', ['n' => $import['created']]) }}
                            </div>
                        @endif

                        {{-- Ошибки строк показываются списком (спека §11.2) --}}
                        @if (! empty($import['errors']))
                            <div class="mt-3 p-4 bg-amber-100 dark:bg-amber-900 text-amber-800 dark:text-amber-200 rounded-lg">
                                <p class="font-semibold">{{ __('Строки с ошибками не записаны:') }}</p>
                                <ul class="mt-2 list-disc list-inside space-y-1 text-sm">
                                    @foreach ($import['errors'] as $error)
                                        <li>{{ __('строка :row — :message', ['row' => $error['row'], 'message' => $error['message']]) }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    @endif

                    <form method="POST" action="{{ route('materials.import') }}" enctype="multipart/form-data"
                          class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center">
                        @csrf
                        <input type="file" name="file" accept=".csv,.xlsx" required
                               class="block w-full sm:w-96 text-sm text-gray-500 dark:text-gray-400 file:mr-3 file:rounded-md file:border-0 file:bg-gray-100 dark:file:bg-gray-700 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-gray-700 dark:file:text-gray-200 hover:file:bg-gray-200 dark:hover:file:bg-gray-600" />
                        <x-primary-button>{{ __('Импортировать') }}</x-primary-button>
                    </form>
                    <x-input-error :messages="$errors->get('file')" class="mt-2" />
                </div>
            @endif

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="flex items-center justify-between gap-3">
                    <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Материалы') }}</h3>

                    @if ($nomenclature && $editing === null)
                        <x-primary-button type="button" x-show="! creating" @click="creating = true">
                            {{ __('Добавить материал') }}
                        </x-primary-button>
                    @endif
                </div>

                @if ($canEdit && ! $canSeeCost)
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Добавление и изменение материалов скрыто: закупочные цены вам не видны.') }}
                    </p>
                @endif

                @if ($editing !== null)
                    @include('stock._material-form', ['material' => $editing])
                @elseif ($nomenclature)
                    <div x-show="creating" x-cloak class="mt-4">
                        @include('stock._material-form', ['material' => null])
                    </div>
                @endif

                @if ($materials->isEmpty())
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('Материалов пока нет') }}</p>
                @else
                    <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($materials as $material)
                            <li class="py-4" x-data="{ adjusting: false }">
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="font-medium text-gray-900 dark:text-gray-100">{{ $material->name }}</span>

                                            @php($isLow = in_array($material->id, $lowIds))
                                            @if ($isLow && (float) $material->stock_qty <= 0)
                                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">
                                                    {{ __('Нет на складе') }}
                                                </span>
                                            @elseif ($isLow)
                                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200">
                                                    {{ __('Ниже минимума') }}
                                                </span>
                                            @endif
                                        </div>

                                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                            {{ __('Остаток') }}: {{ $qty($material->stock_qty) }} {{ $material->unit }}
                                            @if ((float) $material->min_stock_qty > 0)
                                                · {{ __('минимум') }} {{ $qty($material->min_stock_qty) }} {{ $material->unit }}
                                            @endif
                                        </div>
                                    </div>

                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($canSeeCost)
                                            <span class="text-sm text-gray-700 dark:text-gray-300">{{ $money($material->price) }}</span>
                                        @endif

                                        @if ($canEdit)
                                            <x-secondary-button type="button" @click="adjusting = ! adjusting" x-show="! adjusting">
                                                {{ __('±') }}
                                            </x-secondary-button>
                                        @endif

                                        @if ($nomenclature)
                                            <a href="{{ $editing?->id === $material->id ? route('stock.index') : route('stock.index', ['edit' => $material->id]) }}"
                                               class="{{ $linkButtonClass }}">
                                                {{ $editing?->id === $material->id ? __('Закрыть') : __('Изменить') }}
                                            </a>

                                            <form method="POST" action="{{ route('materials.destroy', $material) }}"
                                                  onsubmit="return confirm('{{ __('Удалить материал «:name»?', ['name' => $material->name]) }}')">
                                                @csrf
                                                @method('DELETE')
                                                <x-danger-button>{{ __('Удалить') }}</x-danger-button>
                                            </form>
                                        @endif
                                    </div>
                                </div>

                                @if ($canEdit)
                                    <div x-show="adjusting" x-cloak class="mt-3 border-t border-gray-100 dark:border-gray-700 pt-3">
                                        <form method="POST" action="{{ route('stock.adjust') }}"
                                              class="flex flex-col gap-3 sm:flex-row sm:items-end">
                                            @csrf

                                            <input type="hidden" name="material_id" value="{{ $material->id }}">

                                            <div>
                                                <x-input-label for="adjust-qty-{{ $material->id }}" :value="__('Количество (±)')" />
                                                <x-text-input id="adjust-qty-{{ $material->id }}" name="qty" type="number" step="0.001"
                                                              class="block mt-1 w-28" :value="old('qty')" />
                                            </div>

                                            <div class="sm:w-64">
                                                <x-input-label for="adjust-comment-{{ $material->id }}" :value="__('Комментарий (необязательно)')" />
                                                <x-text-input id="adjust-comment-{{ $material->id }}" name="comment"
                                                              class="block mt-1 w-full" :value="old('comment')" />
                                            </div>

                                            <div class="flex items-center gap-3">
                                                <x-primary-button class="sm:mt-5">{{ __('Записать') }}</x-primary-button>
                                                <x-secondary-button type="button" @click="adjusting = false" class="sm:mt-5">{{ __('Отмена') }}</x-secondary-button>
                                            </div>
                                        </form>
                                        <x-input-error :messages="$errors->get('qty')" class="mt-2" />
                                        <x-input-error :messages="$errors->get('comment')" class="mt-2" />
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
