<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Прибыль') }}
        </h2>
    </x-slot>

    @php
        // Деньги приходят копейками (спека §4), маржа — доля (0,2 = 20 %).
        $money = fn ($kopecks) => number_format(((int) $kopecks) / 100, 2, ',', ' ') . ' ₽';
        $marginPct = fn ($margin) => number_format(((float) $margin) * 100, 1, ',', ' ') . ' %';
        $created = fn (?string $date) => $date === null ? '—' : date('d.m.Y', strtotime($date));
        $qty = fn ($value) => rtrim(rtrim(number_format((float) $value, 3, ',', ' '), '0'), ',');
        // Наценка подписи предложения (спека §5, правило 4): «30 %» вместо «30,00 %».
        $markupPct = rtrim(rtrim(number_format((float) $defaultMarkup, 2, ',', ' '), '0'), ',');
        // Ссылки внутри экрана: текущий пресет (для «своего периода» — с датами), опционально раскрытый заказ.
        $screenUrl = function (?int $orderId = null) use ($preset, $period): string {
            $query = ['preset' => $preset];

            if ($preset === 'custom') {
                $query += ['from' => $period['from'], 'to' => $period['to']];
            }

            if ($orderId !== null) {
                $query['order'] = $orderId;
            }

            return route('reports.index', $query);
        };
        // Колонки денег рендерятся по наличию ключей в данных: контроллер не кладёт
        // их в ответ без прав (критерий 11.5, DECISIONS 37/45). Права одни на все
        // строки, поэтому достаточно первой.
        $firstOrder = $orders[0] ?? null;
        $hasTotals = is_array($firstOrder) && array_key_exists('total', $firstOrder);
        $hasMargins = is_array($firstOrder) && array_key_exists('margin', $firstOrder);
        $columns = 5 + ($hasTotals ? 1 : 0) + ($hasMargins ? 1 : 0);
        $firstItem = $breakdown['items'][0] ?? null;
        $hasItemPrices = is_array($firstItem) && array_key_exists('unit_price', $firstItem);
        $hasItemCost = is_array($firstItem) && array_key_exists('plan_cost', $firstItem);
        $hasItemProfit = is_array($firstItem) && array_key_exists('line_profit', $firstItem);
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if ($errors->any())
                <div class="p-4 bg-red-100 dark:bg-red-900 text-red-800 dark:text-red-200 rounded-lg">
                    <ul class="list-disc list-inside space-y-1">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- Блок «Отчёт за период» (спека §8.5): пресеты и свой период, всё GET-формой --}}
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Отчёт за период') }}</h3>

                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        {{ __(':from — :to', ['from' => $created($period['from']), 'to' => $created($period['to'])]) }}
                    </p>
                </div>

                <div class="mt-4 flex flex-wrap items-center gap-2">
                    @foreach ($presets as $key => $label)
                        <a href="{{ route('reports.index', ['preset' => $key]) }}"
                           class="inline-flex items-center rounded-md px-3 py-1.5 text-sm font-medium transition ease-in-out duration-150
                                  {{ $preset === $key
                                      ? 'bg-indigo-600 text-white'
                                      : 'bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-300 dark:hover:bg-gray-600' }}">
                            {{ $label }}
                        </a>
                    @endforeach
                </div>

                {{-- «Свой период» раскрыт: обе даты и «Применить» --}}
                @if ($preset === 'custom')
                    <form method="GET" action="{{ route('reports.index') }}" class="mt-4 flex flex-wrap items-end gap-3">
                        <input type="hidden" name="preset" value="custom">

                        <div>
                            <x-input-label for="period-from" :value="__('С')" />
                            <x-text-input id="period-from" name="from" type="date" class="block mt-1 w-40" :value="old('from', $period['from'])" />
                            <x-input-error :messages="$errors->get('from')" class="mt-2" />
                        </div>

                        <div>
                            <x-input-label for="period-to" :value="__('по')" />
                            <x-text-input id="period-to" name="to" type="date" class="block mt-1 w-40" :value="old('to', $period['to'])" />
                            <x-input-error :messages="$errors->get('to')" class="mt-2" />
                        </div>

                        <x-primary-button class="mb-0.5">{{ __('Применить') }}</x-primary-button>
                    </form>
                @endif
            </div>

            {{-- Сводка периода: себестоимость и прибыль приходят только с правами (спека §6.3) --}}
            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4">
                <div class="p-4 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Заказов') }}</div>
                    <div class="mt-1 text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ $summary['orders_count'] }}</div>
                </div>

                <div class="p-4 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Выручка') }}</div>
                    <div class="mt-1 text-xl sm:text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ $money($summary['revenue']) }}</div>
                </div>

                @if (array_key_exists('cost', $summary))
                    <div class="p-4 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Себестоимость') }}</div>
                        <div class="mt-1 text-xl sm:text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ $money($summary['cost']) }}</div>
                    </div>
                @endif

                @if (array_key_exists('profit', $summary))
                    <div class="p-4 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Прибыль') }}</div>
                        <div class="mt-1 text-xl sm:text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ $money($summary['profit']) }}</div>
                    </div>
                @endif

                @if (array_key_exists('margin', $summary) && $summary['margin'] !== null)
                    <div class="p-4 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Маржа') }}</div>
                        <div class="mt-1 text-xl sm:text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ $marginPct($summary['margin']) }}</div>
                    </div>
                @endif
            </div>

            {{-- Заказы периода с маржой (спека §8.5) --}}
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Заказы периода') }}</h3>

                @if (empty($orders))
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('Заказов в периоде нет') }}</p>
                @else
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-left text-xs text-gray-500 dark:text-gray-400">
                                    <th class="py-2 pr-2 font-medium">{{ __('Разбивка') }}</th>
                                    <th class="py-2 pr-4 font-medium">{{ __('Номер') }}</th>
                                    <th class="py-2 pr-4 font-medium">{{ __('Клиент') }}</th>
                                    <th class="py-2 pr-4 font-medium">{{ __('Статус') }}</th>
                                    <th class="py-2 font-medium">{{ __('Создан') }}</th>
                                    @if ($hasTotals)
                                        <th class="py-2 font-medium text-right">{{ __('Сумма') }}</th>
                                    @endif
                                    @if ($hasMargins)
                                        <th class="py-2 font-medium text-right">{{ __('Маржа') }}</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach ($orders as $row)
                                    @php($low = array_key_exists('is_low_margin', $row) && $row['is_low_margin'])
                                    <tr class="align-top">
                                        <td class="py-3 pr-2">
                                            <a href="{{ $screenUrl($row['id']) }}" title="{{ __('Показать разбивку') }}"
                                               aria-label="{{ __('Показать разбивку') }}"
                                               class="text-indigo-600 dark:text-indigo-400 hover:text-indigo-500 dark:hover:text-indigo-300">
                                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                                                </svg>
                                            </a>
                                        </td>

                                        <td class="py-3 pr-4 font-medium text-gray-900 dark:text-gray-100">{{ $row['number'] }}</td>
                                        <td class="py-3 pr-4 text-gray-700 dark:text-gray-300">{{ $row['client'] ?? __('без клиента') }}</td>
                                        <td class="py-3 pr-4">
                                            @if ($row['status'] !== null)
                                                <x-order-status-badge :status="$row['status']" />
                                            @endif
                                        </td>
                                        <td class="py-3 whitespace-nowrap text-gray-700 dark:text-gray-300">{{ $created($row['created_at']) }}</td>

                                        @if ($hasTotals)
                                            <td class="py-3 whitespace-nowrap text-right text-gray-800 dark:text-gray-200">
                                                {{ array_key_exists('total', $row) ? $money($row['total']) : '—' }}
                                            </td>
                                        @endif

                                        @if ($hasMargins)
                                            <td class="py-3 whitespace-nowrap text-right {{ $low ? 'font-medium text-red-600 dark:text-red-400' : 'text-gray-800 dark:text-gray-200' }}">
                                                {{ $row['margin'] === null ? '—' : $marginPct($row['margin']) }}
                                            </td>
                                        @endif
                                    </tr>

                                    {{-- Правило 4 (спека §5): цена с наценкой рядом с низкомаржинальным заказом --}}
                                    @if ($low && array_key_exists('suggested_price', $row))
                                        <tr class="bg-amber-50 dark:bg-amber-900/40">
                                            <td colspan="{{ $columns }}" class="py-2 pr-4 text-xs text-amber-800 dark:text-amber-200">
                                                {{ __('Предложение: цена с наценкой :markup %: :price', ['markup' => $markupPct, 'price' => $money($row['suggested_price'])]) }}
                                            </td>
                                        </tr>
                                    @endif
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            {{-- Разбивка раскрытого заказа (?order=ID, спека §8.5) --}}
            @if ($breakdown !== null)
                <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">
                                {{ __('Разбивка заказа :number', ['number' => $breakdown['number']]) }}
                            </h3>

                            <div class="mt-1 flex flex-wrap items-center gap-2 text-sm text-gray-500 dark:text-gray-400">
                                @if ($breakdown['status'] !== null)
                                    <x-order-status-badge :status="$breakdown['status']" />
                                @endif

                                <span>{{ $breakdown['client'] ?? __('без клиента') }}</span>
                                <span class="mx-1">·</span>
                                <span>{{ __('создан') }}: {{ $created($breakdown['created_at']) }}</span>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-4 shrink-0">
                            <a href="{{ route('orders.show', $breakdown['order_id']) }}"
                               class="text-sm text-indigo-600 dark:text-indigo-400 hover:underline">
                                {{ __('Открыть карточку заказа') }}
                            </a>

                            <a href="{{ $screenUrl() }}"
                               class="text-sm text-gray-500 dark:text-gray-400 underline hover:text-gray-700 dark:hover:text-gray-300">
                                {{ __('Скрыть разбивку') }}
                            </a>
                        </div>
                    </div>

                    {{-- Итоги заказа: по наличию ключей (права применены на сервере) --}}
                    <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        @if (array_key_exists('total', $breakdown))
                            <div class="p-3 bg-gray-50 dark:bg-gray-700/50 rounded-lg">
                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Выручка') }}</div>
                                <div class="mt-1 text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $money($breakdown['total']) }}</div>
                            </div>
                        @endif

                        @if (array_key_exists('plan_cost', $breakdown))
                            <div class="p-3 bg-gray-50 dark:bg-gray-700/50 rounded-lg">
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ __('План') }}
                                    @if ($breakdown['cost_basis'] === 'fact')
                                        ({{ __('списано') }})
                                    @endif
                                </div>
                                <div class="mt-1 text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $money($breakdown['plan_cost']) }}</div>
                            </div>
                        @endif

                        @if (array_key_exists('fact_cost', $breakdown))
                            <div class="p-3 bg-gray-50 dark:bg-gray-700/50 rounded-lg">
                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Факт') }}</div>
                                <div class="mt-1 text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $money($breakdown['fact_cost']) }}</div>
                            </div>

                            <div class="p-3 bg-gray-50 dark:bg-gray-700/50 rounded-lg">
                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Отклонение') }}</div>
                                <div class="mt-1 text-lg font-semibold {{ $breakdown['deviation'] > 0
                                    ? 'text-red-600 dark:text-red-400'
                                    : ($breakdown['deviation'] < 0 ? 'text-green-700 dark:text-green-400' : 'text-gray-900 dark:text-gray-100') }}">
                                    {{ ($breakdown['deviation'] >= 0 ? '+' : '−').$money(abs($breakdown['deviation'])) }}
                                </div>
                            </div>
                        @endif

                        @if (array_key_exists('cost', $breakdown))
                            <div class="p-3 bg-gray-50 dark:bg-gray-700/50 rounded-lg">
                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Себестоимость') }}</div>
                                <div class="mt-1 text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $money($breakdown['cost']) }}</div>
                            </div>
                        @endif

                        @if (array_key_exists('profit', $breakdown))
                            <div class="p-3 bg-gray-50 dark:bg-gray-700/50 rounded-lg">
                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Прибыль') }}</div>
                                <div class="mt-1 text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $money($breakdown['profit']) }}</div>
                            </div>
                        @endif

                        @if (array_key_exists('margin', $breakdown) && $breakdown['margin'] !== null)
                            <div class="p-3 bg-gray-50 dark:bg-gray-700/50 rounded-lg">
                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Маржа') }}</div>
                                <div class="mt-1 text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $marginPct($breakdown['margin']) }}</div>
                            </div>
                        @endif
                    </div>

                    <h4 class="mt-6 text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Позиции') }}</h4>

                    @if (empty($breakdown['items']))
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Позиций пока нет') }}</p>
                    @else
                        <div class="mt-2 overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="text-left text-xs text-gray-500 dark:text-gray-400">
                                        <th class="py-2 pr-4 font-medium">{{ __('Изделие') }}</th>
                                        <th class="py-2 pr-4 font-medium">{{ __('Кол-во') }}</th>
                                        @if ($hasItemPrices)
                                            <th class="py-2 pr-4 font-medium">{{ __('Цена') }}</th>
                                            <th class="py-2 pr-4 font-medium text-right">{{ __('Сумма') }}</th>
                                        @endif
                                        @if ($hasItemCost)
                                            <th class="py-2 pr-4 font-medium text-right">{{ __('Себестоимость') }}</th>
                                        @endif
                                        @if ($hasItemProfit)
                                            <th class="py-2 font-medium text-right">{{ __('Прибыль') }}</th>
                                        @endif
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    @foreach ($breakdown['items'] as $item)
                                        <tr class="text-gray-800 dark:text-gray-200">
                                            <td class="py-2 pr-4">{{ $item['product_name'] ?? '—' }}</td>
                                            <td class="py-2 pr-4">{{ $qty($item['qty']) }}</td>
                                            @if ($hasItemPrices)
                                                <td class="py-2 pr-4">{{ array_key_exists('unit_price', $item) ? $money($item['unit_price']) : '—' }}</td>
                                                <td class="py-2 pr-4 text-right">{{ array_key_exists('line_total', $item) ? $money($item['line_total']) : '—' }}</td>
                                            @endif
                                            @if ($hasItemCost)
                                                <td class="py-2 pr-4 text-right">
                                                    {{ array_key_exists('line_cost', $item) ? $money($item['line_cost']) : '—' }}
                                                </td>
                                            @endif
                                            @if ($hasItemProfit)
                                                <td class="py-2 text-right">{{ array_key_exists('line_profit', $item) ? $money($item['line_profit']) : '—' }}</td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
