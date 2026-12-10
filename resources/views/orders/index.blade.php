<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ term('order', 'Заказы') }}
        </h2>
    </x-slot>

    @php
        // Деньги приходят копейками (спека §4). $creating — панель создания снова
        // открыта после ошибки валидации, чтобы были видны ошибки и старый ввод.
        $money = fn ($kopecks) => number_format(((int) $kopecks) / 100, 2, ',', ' ') . ' ₽';
        $today = now()->toDateString();
        // Понятие отрасли (спека §4.4): слово словаря без склонений, в фразах — с маленькой буквы.
        $orderTerm = term('order', 'Заказ');
        $creating = $canCreate && $errors->any() && (old('client_id') !== null || old('items') !== null);
        // Строки позиций: старый ввод при ошибке валидации, иначе одна пустая строка.
        $oldItems = old('items');
        $rowsInit = is_array($oldItems) && $oldItems !== []
            ? array_values(array_map(fn ($row, $i) => [
                'uid' => $i + 1,
                'product_id' => $row['product_id'] ?? '',
                'qty' => $row['qty'] ?? 1,
            ], $oldItems, array_keys($oldItems)))
            : [['uid' => 1, 'product_id' => '', 'qty' => 1]];
        $selectClass = 'block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm';
        $linkButtonClass = 'inline-flex items-center px-4 py-2 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-500 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-300 uppercase tracking-widest shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150';
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6"
             x-data="{
                creating: @js($creating),
                rows: @js($rowsInit),
                seq: {{ count($rowsInit) }},
                rub: @js(((int) (old('prepayment') ?? 0)) / 100),
                addRow() { this.rows.push({ uid: ++this.seq, product_id: '', qty: 1 }); },
                removeRow(index) { this.rows.splice(index, 1); },
             }">
            @if (session('success'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ session('success') }}
                </div>
            @endif

            @if (session('warnings'))
                <div class="p-4 bg-amber-100 dark:bg-amber-900 text-amber-800 dark:text-amber-200 rounded-lg">
                    <ul class="list-disc list-inside space-y-1">
                        @foreach ((array) session('warnings') as $warning)
                            <li>{{ $warning }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- Показатели сверху (спека §8.1, §9). «К получению» — деньги, исполнителю не видны. --}}
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                <div class="p-4 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('В работе') }}</div>
                    <div class="mt-1 text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ $metrics['in_work'] }}</div>
                </div>

                <div class="p-4 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('К отгрузке') }}</div>
                    <div class="mt-1 text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ $metrics['to_ship'] }}</div>
                </div>

                @if ($canPrices)
                    <div class="p-4 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('К получению') }}</div>
                        <div class="mt-1 text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ $money($metrics['to_receive']) }}</div>
                    </div>
                @endif

                <a href="{{ route('orders.index', ['due' => 'overdue']) }}"
                   class="p-4 bg-white dark:bg-gray-800 shadow sm:rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700 transition ease-in-out duration-150">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Просроченные') }}</div>
                    <div class="mt-1 text-2xl font-semibold {{ $metrics['overdue'] > 0 ? 'text-red-600 dark:text-red-400' : 'text-gray-900 dark:text-gray-100' }}">
                        {{ $metrics['overdue'] }}
                    </div>
                </a>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                    <form method="GET" action="{{ route('orders.index') }}" class="flex flex-wrap items-end gap-3">
                        <div>
                            <x-input-label for="status-filter" :value="__('Статус')" />
                            <select id="status-filter" name="status" onchange="this.form.submit()" class="{{ $selectClass }}">
                                <option value="">{{ __('Все статусы') }}</option>
                                @foreach ($statuses as $status)
                                    <option value="{{ $status->key }}" @selected($statusFilter === $status->key)>{{ $status->name }}</option>
                                @endforeach
                            </select>
                        </div>

                        <label class="flex items-center gap-2 pb-2.5 text-sm text-gray-600 dark:text-gray-300">
                            <input type="checkbox" name="due" value="overdue" onchange="this.form.submit()"
                                   @checked($dueFilter === 'overdue')
                                   class="rounded border-gray-300 dark:border-gray-700 text-indigo-600 dark:bg-gray-900 focus:ring-indigo-500" />
                            {{ __('Просроченные') }}
                        </label>

                        @if ($statusFilter !== '' || $dueFilter !== '')
                            <a href="{{ route('orders.index') }}" class="pb-2.5 text-sm text-gray-500 dark:text-gray-400 underline hover:text-gray-700 dark:hover:text-gray-300">
                                {{ __('Сбросить') }}
                            </a>
                        @endif
                    </form>

                    <div class="flex flex-wrap items-center gap-2">
                        <a href="{{ route('tasks.index') }}" class="{{ $linkButtonClass }}">{{ __('Задания') }}</a>

                        @if ($canCreate)
                            <x-primary-button type="button" x-show="! creating" @click="creating = true">
                                {{ __('Новый') }} {{ mb_lcfirst($orderTerm) }}
                            </x-primary-button>
                        @endif
                    </div>
                </div>

                @if ($canCreate)
                    <div x-show="creating" x-cloak class="mt-4 border border-gray-200 dark:border-gray-700 rounded-lg p-4">
                        <form method="POST" action="{{ route('orders.store') }}">
                            @csrf

                            <h4 class="font-medium text-gray-900 dark:text-gray-100">{{ __('Новый') }} {{ mb_lcfirst($orderTerm) }}</h4>

                            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                                <div>
                                    <x-input-label for="order-client" :value="__('Клиент')" />
                                    <select id="order-client" name="client_id" required class="{{ $selectClass }}">
                                        <option value="">{{ __('Выберите клиента') }}</option>
                                        @foreach ($clients as $client)
                                            <option value="{{ $client->id }}" @selected(old('client_id') == $client->id)>
                                                {{ $client->name }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <x-input-error :messages="$errors->get('client_id')" class="mt-2" />
                                </div>

                                <div>
                                    <x-input-label for="order-due" :value="__('Срок')" />
                                    <x-text-input id="order-due" name="due_date" type="date" class="block mt-1 w-full" :value="old('due_date')" />
                                    <x-input-error :messages="$errors->get('due_date')" class="mt-2" />
                                </div>

                                {{-- Объект обслуживания (спека §4.3): показывается, только если в мастерской есть объекты --}}
                                @if ($assets->isNotEmpty())
                                    <div>
                                        <x-input-label for="order-asset" :value="term('asset', 'Объект')" />
                                        <select id="order-asset" name="asset_id" class="{{ $selectClass }}">
                                            <option value="">{{ __('Не указан') }}</option>
                                            @foreach ($assets as $asset)
                                                <option value="{{ $asset->id }}" @selected(old('asset_id') == $asset->id)>
                                                    {{ $asset->title }}
                                                    @if ($asset->client)
                                                        ({{ $asset->client->name }})
                                                    @endif
                                                </option>
                                            @endforeach
                                        </select>
                                        <x-input-error :messages="$errors->get('asset_id')" class="mt-2" />
                                    </div>
                                @endif
                            </div>

                            {{-- Свои поля заказа (спека §4.4) --}}
                            @if ($orderFieldDefs->isNotEmpty())
                                <div class="mt-4">
                                    <h5 class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Свои поля') }}</h5>
                                    <div class="mt-2 grid gap-4 sm:grid-cols-2">
                                        <x-custom-field-inputs :defs="$orderFieldDefs" />
                                    </div>
                                </div>
                            @endif

                            <div class="mt-4">
                                <h5 class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Позиции') }}</h5>

                                <div class="mt-2 space-y-2">
                                    <template x-for="(row, index) in rows" :key="row.uid">
                                        <div class="flex items-center gap-2">
                                            <select :name="`items[${index}][product_id]`" x-model="row.product_id" class="min-w-0 flex-1 {{ $selectClass }} mt-0">
                                                <option value="">{{ __('Выберите изделие') }}</option>
                                                @foreach ($products as $product)
                                                    <option value="{{ $product->id }}">{{ $product->name }}</option>
                                                @endforeach
                                            </select>

                                            <input type="number" :name="`items[${index}][qty]`" min="0" step="0.001" x-model.number="row.qty" title="Количество"
                                                   class="w-24 shrink-0 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 shadow-sm" />

                                            <button type="button" @click="removeRow(index)" title="Убрать строку"
                                                    class="shrink-0 text-gray-400 hover:text-red-600 dark:hover:text-red-400">×</button>
                                        </div>
                                    </template>
                                </div>

                                <button type="button" @click="addRow()"
                                        class="mt-3 text-sm font-medium text-indigo-600 dark:text-indigo-400 hover:text-indigo-500 dark:hover:text-indigo-300">
                                    + {{ __('Добавить позицию') }}
                                </button>
                                <x-input-error :messages="$errors->get('items.*.product_id')" class="mt-2" />
                                <x-input-error :messages="$errors->get('items.*.qty')" class="mt-2" />
                            </div>

                            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                                <div>
                                    <x-input-label for="order-prepayment" :value="__('Предоплата, ₽')" />
                                    <x-text-input id="order-prepayment" type="number" min="0" step="0.01"
                                                  x-model.number="rub" class="block mt-1 w-full" />
                                    {{-- в БД деньги хранятся копейками --}}
                                    <input type="hidden" name="prepayment" :value="Math.round((Number(rub) || 0) * 100)">
                                    <x-input-error :messages="$errors->get('prepayment')" class="mt-2" />
                                </div>

                                <div>
                                    <x-input-label for="order-note" :value="__('Заметка')" />
                                    <textarea id="order-note" name="note" rows="2"
                                              class="block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm">{{ old('note') }}</textarea>
                                    <x-input-error :messages="$errors->get('note')" class="mt-2" />
                                </div>
                            </div>

                            <div class="mt-4 flex flex-wrap items-center gap-3">
                                <x-primary-button>{{ __('Создать') }} {{ mb_lcfirst($orderTerm) }}</x-primary-button>
                                <x-secondary-button type="button" @click="creating = false">{{ __('Отмена') }}</x-secondary-button>
                            </div>
                        </form>
                    </div>
                @endif

                @if (empty($orders))
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('Заказов пока нет') }}</p>
                @else
                    <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($orders as $row)
                            @php($overdue = $row['due_date'] !== null && $row['due_date'] < $today)
                            <li class="flex flex-col gap-3 py-4 lg:flex-row lg:items-center lg:justify-between">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <a href="{{ route('orders.show', $row['id']) }}"
                                           class="font-medium text-indigo-600 dark:text-indigo-400 hover:underline">
                                            {{ $orderTerm }} {{ $row['number'] }}
                                        </a>

                                        @if ($row['status'] !== null)
                                            <x-order-status-badge :status="$row['status']" />
                                        @endif

                                        @if ($overdue)
                                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">
                                                {{ __('Просрочен') }}
                                            </span>
                                        @endif
                                    </div>

                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        <span>{{ $clients->firstWhere('id', $row['client_id'])?->name ?? __('без клиента') }}</span>

                                        @if ($row['due_date'] !== null)
                                            <span class="mx-1">·</span>
                                            <span class="{{ $overdue ? 'text-red-600 dark:text-red-400 font-medium' : '' }}">
                                                {{ __('срок') }}: {{ date('d.m.Y', strtotime($row['due_date'])) }}
                                            </span>
                                        @endif
                                    </div>
                                </div>

                                {{-- Суммы видны только с orders.view scope «all» (критерий 11.5) --}}
                                @if ($canPrices)
                                    <div class="whitespace-nowrap text-sm text-gray-700 dark:text-gray-300">
                                        {{ $money($row['total']) }}
                                        @if ($row['balance_due'] > 0)
                                            <span class="text-xs text-gray-500 dark:text-gray-400">
                                                ({{ __('остаток') }} {{ $money($row['balance_due']) }})
                                            </span>
                                        @endif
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
