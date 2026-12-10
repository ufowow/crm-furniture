@php
    // Деньги приходят копейками (спека §4); $prepayRub — предоплата в рублях для формы правки.
    $money = fn ($kopecks) => number_format(((int) $kopecks) / 100, 2, ',', ' ') . ' ₽';
    $today = now()->toDateString();
    // Понятие отрасли (спека §4.4): до секции header, она рендерится раньше.
    $orderTerm = term('order', 'Заказ');
    $overdue = $order['due_date'] !== null && $order['due_date'] < $today;
    $selectClass = 'block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm';
    $taskStatuses = ['todo' => 'Ожидает', 'in_progress' => 'В работе', 'done' => 'Готово'];
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
                {{ $orderTerm }} {{ $order['number'] }}
            </h2>

            <a href="{{ route('orders.index') }}"
               class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300 underline">
                {{ __('К списку заказов') }}
            </a>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ session('success') }}
                </div>
            @endif

            {{-- Предупреждения о нехватке материалов при смене статуса (спека §5, правило 2) --}}
            @if (session('warnings'))
                <div class="p-4 bg-amber-100 dark:bg-amber-900 text-amber-800 dark:text-amber-200 rounded-lg">
                    <h3 class="font-semibold">{{ __('Не хватило материалов') }}</h3>
                    <ul class="mt-2 list-disc list-inside space-y-1">
                        @foreach ((array) session('warnings') as $warning)
                            <li>{{ $warning }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($errors->any())
                <div class="p-4 bg-red-100 dark:bg-red-900 text-red-800 dark:text-red-200 rounded-lg">
                    <ul class="list-disc list-inside space-y-1">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">
                                {{ $orderTerm }} {{ $order['number'] }}
                            </h3>

                            @if ($order['status'] !== null)
                                <x-order-status-badge :status="$order['status']" />
                            @endif

                            @if ($overdue)
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">
                                    {{ __('Просрочен') }}
                                </span>
                            @endif
                        </div>

                        <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('Клиент') }}: {{ $clientName ?? __('без клиента') }}

                            {{-- Объект обслуживания (спека §4.3): автомобиль клиента автомастерской --}}
                            @if ($assetTitle)
                                <span class="mx-1">·</span>
                                <span>{{ term('asset', 'Объект') }}: {{ $assetTitle }}</span>
                            @endif

                            @if ($order['due_date'] !== null)
                                <span class="mx-1">·</span>
                                <span class="{{ $overdue ? 'text-red-600 dark:text-red-400 font-medium' : '' }}">
                                    {{ __('срок') }}: {{ date('d.m.Y', strtotime($order['due_date'])) }}
                                </span>
                            @endif
                        </div>

                        @if ($order['note'])
                            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300 whitespace-pre-line">{{ $order['note'] }}</p>
                        @endif
                    </div>

                    @if ($canChangeStatus)
                        <form method="POST" action="{{ route('orders.status', $order['id']) }}"
                              class="flex flex-wrap items-end gap-2 shrink-0">
                            @csrf
                            <div>
                                <x-input-label for="order-status" :value="__('Статус')" />
                                <select id="order-status" name="status_id" class="mt-1 w-48 {{ $selectClass }}">
                                    @foreach ($statuses as $status)
                                        <option value="{{ $status->id }}" @selected($order['status'] !== null && $order['status']['id'] === $status->id)>
                                            {{ $status->name }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <x-primary-button class="mb-0.5">{{ __('Изменить') }}</x-primary-button>
                        </form>
                    @endif
                </div>

                <h4 class="mt-6 text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Позиции') }}</h4>

                @if (empty($order['items']))
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Позиций пока нет') }}</p>
                @else
                    <table class="mt-2 w-full text-sm">
                        <thead>
                            <tr class="text-left text-xs text-gray-500 dark:text-gray-400">
                                <th class="py-2 font-medium">{{ __('Изделие') }}</th>
                                <th class="py-2 font-medium">{{ __('Кол-во') }}</th>
                                @if ($canPrices)
                                    <th class="py-2 font-medium">{{ __('Цена') }}</th>
                                    <th class="py-2 font-medium text-right">{{ __('Сумма') }}</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($order['items'] as $item)
                                <tr class="text-gray-800 dark:text-gray-200">
                                    <td class="py-2 pr-4">{{ $item['product_name'] }}</td>
                                    <td class="py-2 pr-4">{{ rtrim(rtrim(number_format((float) $item['qty'], 3, ',', ' '), '0'), ',') }}</td>
                                    @if ($canPrices)
                                        <td class="py-2 pr-4">{{ $money($item['unit_price']) }}</td>
                                        {{-- Сумма строки как на бэкенде: qty × цена, округление до копейки --}}
                                        <td class="py-2 text-right">{{ $money((int) round($item['unit_price'] * (float) $item['qty'])) }}</td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif

                {{-- Итого, предоплата и остаток — только с orders.view scope «all» (критерий 11.5) --}}
                @if ($canPrices)
                    <div class="mt-4 space-y-1 text-sm">
                        <div class="flex items-center justify-between">
                            <span class="text-gray-500 dark:text-gray-400">{{ __('Итого') }}</span>
                            <span class="font-semibold text-gray-900 dark:text-gray-100">{{ $money($order['total']) }}</span>
                        </div>

                        <div class="flex items-center justify-between">
                            <span class="text-gray-500 dark:text-gray-400">{{ __('Предоплата') }}</span>
                            <span class="text-gray-800 dark:text-gray-200">{{ $money($order['prepayment']) }}</span>
                        </div>

                        <div class="flex items-center justify-between">
                            <span class="text-gray-500 dark:text-gray-400">{{ __('Остаток к оплате') }}</span>
                            <span class="{{ $order['balance_due'] > 0 ? 'font-semibold text-gray-900 dark:text-gray-100' : 'text-gray-800 dark:text-gray-200' }}">
                                {{ $money($order['balance_due']) }}
                            </span>
                        </div>

                        @if (array_key_exists('margin', $order) && $order['margin'] !== null)
                            <div class="flex items-center justify-between"
                                 @class(['text-amber-700 dark:text-amber-300 font-medium' => $order['is_low_margin'], 'text-gray-800 dark:text-gray-200' => ! $order['is_low_margin']])>
                                <span>
                                    {{ __('Маржа') }}
                                    @if ($order['is_low_margin'])
                                        — {{ __('ниже порога') }}
                                    @endif
                                </span>
                                <span>{{ number_format($order['margin'] * 100, 1, ',', ' ') }} %</span>
                            </div>
                        @endif
                    </div>
                @endif

                {{-- Себестоимость: план и факт (дополнение №1 §2.3) — по правам на себестоимость --}}
                @if ($canCost && array_key_exists('plan_cost', $order))
                    <div class="mt-4 rounded-lg bg-gray-50 dark:bg-gray-700/50 p-3 space-y-1 text-sm">
                        <div class="flex items-center justify-between">
                            <span class="text-gray-500 dark:text-gray-400">
                                {{ __('Себестоимость: план') }}
                                <span class="ml-1 text-xs">({{ $order['cost_basis'] === 'fact' ? __('списано') : __('до списания') }})</span>
                            </span>
                            <span class="font-medium text-gray-800 dark:text-gray-200">{{ $money($order['plan_cost']) }}</span>
                        </div>

                        @if (array_key_exists('fact_cost', $order))
                            <div class="flex items-center justify-between">
                                <span class="text-gray-500 dark:text-gray-400">{{ __('факт') }}</span>
                                <span class="text-gray-800 dark:text-gray-200">{{ $money($order['fact_cost']) }}</span>
                            </div>

                            <div class="flex items-center justify-between">
                                <span class="text-gray-500 dark:text-gray-400">{{ __('отклонение') }}</span>
                                <span class="{{ $order['deviation'] > 0
                                    ? 'font-medium text-red-600 dark:text-red-400'
                                    : ($order['deviation'] < 0 ? 'font-medium text-green-700 dark:text-green-400' : 'text-gray-800 dark:text-gray-200') }}">
                                    {{ ($order['deviation'] >= 0 ? '+' : '−').$money(abs($order['deviation'])) }}
                                </span>
                            </div>
                        @endif

                        @if ($canRecalcPlan)
                            <form method="POST" action="{{ route('orders.recalc_plan', $order['id']) }}" class="pt-1"
                                  onsubmit="return confirm('{{ __('Пересчитать план заказа по текущим ценам?') }}')">
                                @csrf
                                <x-secondary-button class="!text-xs">{{ __('Пересчитать план по текущим ценам') }}</x-secondary-button>
                            </form>
                        @endif
                    </div>
                @endif

                {{-- Предупреждение о текущей марже до списания (дополнение №1 §2.5, правило 10) --}}
                @if ($currentMarginLow && array_key_exists('current_margin', $order))
                    <div class="mt-4 rounded-lg bg-amber-100 dark:bg-amber-900 text-amber-800 dark:text-amber-200 p-3 text-sm font-medium">
                        {{ __('Текущая маржа по текущим ценам: :percent % — ниже порога', ['percent' => number_format($order['current_margin'] * 100, 1, ',', ' ')]) }}
                    </div>
                @endif

                @if ($canEdit)
                    <div class="mt-4" x-data="{ editing: false, rub: @js(((int) $order['prepayment']) / 100) }">
                        <button type="button" @click="editing = ! editing"
                                class="text-sm font-medium text-indigo-600 dark:text-indigo-400 hover:text-indigo-500 dark:hover:text-indigo-300">
                            {{ __('Изменить предоплату') }}
                        </button>

                        <form method="POST" action="{{ route('orders.update', $order['id']) }}"
                              class="mt-3 flex flex-wrap items-end gap-3" x-show="editing" x-cloak>
                            @csrf
                            @method('PATCH')

                            <div>
                                <x-input-label for="order-prepayment" :value="__('Предоплата, ₽')" />
                                <x-text-input id="order-prepayment" type="number" min="0" step="0.01"
                                              x-model.number="rub" class="block mt-1 w-40" />
                                {{-- в БД деньги хранятся копейками --}}
                                <input type="hidden" name="prepayment" :value="Math.round((Number(rub) || 0) * 100)">
                            </div>

                            <x-primary-button class="mb-0.5">{{ __('Сохранить') }}</x-primary-button>
                            <x-secondary-button type="button" @click="editing = false" class="mb-0.5">{{ __('Отмена') }}</x-secondary-button>
                        </form>
                    </div>
                @endif

                @if ($canDelete)
                    <form method="POST" action="{{ route('orders.destroy', $order['id']) }}" class="mt-6"
                          onsubmit="return confirm('{{ __('Удалить заказ :number?', ['number' => $order['number']]) }}')">
                        @csrf
                        @method('DELETE')
                        <x-danger-button>
                            {{ __('Удалить заказ') }}
                        </x-danger-button>
                    </form>
                @endif
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Задания') }}</h3>

                @if ($canAssign)
                    <form method="POST" action="{{ route('tasks.store') }}" class="mt-3 flex flex-wrap items-end gap-3">
                        @csrf
                        <input type="hidden" name="order_id" value="{{ $order['id'] }}">

                        <div class="grow max-w-md">
                            <x-input-label for="task-title" :value="__('Новое задание')" />
                            <x-text-input id="task-title" name="title" class="block mt-1 w-full" required
                                          placeholder="{{ __('Например: покраска каркаса') }}" />
                            <x-input-error :messages="$errors->get('title')" class="mt-2" />
                        </div>

                        <x-primary-button class="mb-0.5">{{ __('Добавить') }}</x-primary-button>
                    </form>
                @endif

                @if (empty($tasks))
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('Заданий пока нет') }}</p>
                @else
                    <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($tasks as $task)
                            <li class="flex flex-col gap-3 py-3 lg:flex-row lg:items-center lg:justify-between">
                                <div class="min-w-0">
                                    <div class="font-medium text-gray-900 dark:text-gray-100">{{ $task['title'] }}</div>
                                    <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                        {{ $taskStatuses[$task['status']] ?? $task['status'] }}
                                        @if ($task['assignee_name'])
                                            <span class="mx-1">·</span>{{ $task['assignee_name'] }}
                                        @else
                                            <span class="mx-1">·</span>{{ __('свободно') }}
                                        @endif
                                    </div>
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    @if ($scopeTake !== null && $task['status'] === 'todo'
                                        && ($task['assignee_id'] === null || $task['assignee_id'] === $userId || $scopeTake === 'all'))
                                        <form method="POST" action="{{ route('tasks.take', $task['id']) }}">
                                            @csrf
                                            <x-secondary-button>{{ __('Взять') }}</x-secondary-button>
                                        </form>
                                    @endif

                                    @if ($scopeComplete !== null && $task['status'] === 'in_progress'
                                        && ($task['assignee_id'] === $userId || $scopeComplete === 'all'))
                                        <form method="POST" action="{{ route('tasks.complete', $task['id']) }}">
                                            @csrf
                                            <x-primary-button>{{ __('Завершить') }}</x-primary-button>
                                        </form>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            {{-- Блок «Документы» (спека §8.1, §8.5): автогенерированный акт триггера «Отгружен» появляется здесь же --}}
            @if ($canViewDocuments || $canGenerate)
                @php
                    // В форме генерации выбран шаблон по умолчанию (счёт/акт), иначе первый в списке.
                    $defaultTemplateId = $documentTemplates->firstWhere('is_default', true)?->id ?? $documentTemplates->first()?->id;
                @endphp

                <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                    <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                        <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Документы') }}</h3>

                        @if ($canGenerate && $documentTemplates->isNotEmpty())
                            <form method="POST" action="{{ route('orders.documents.store', $order['id']) }}"
                                  class="flex flex-wrap items-end gap-2 shrink-0">
                                @csrf
                                <div>
                                    <x-input-label for="document-template" :value="__('Шаблон')" />
                                    <select id="document-template" name="template_id" class="mt-1 w-56 {{ $selectClass }}">
                                        @foreach ($documentTemplates as $template)
                                            <option value="{{ $template->id }}" @selected($template->id === $defaultTemplateId)>
                                                {{ $template->name }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <x-primary-button class="mb-0.5">{{ __('Сгенерировать') }}</x-primary-button>
                            </form>
                        @endif
                    </div>

                    @if ($canViewDocuments)
                        @if ($documents->isEmpty())
                            <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('Документов пока нет') }}</p>
                        @else
                            <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach ($documents as $document)
                                    <li class="flex flex-col gap-3 py-3 lg:flex-row lg:items-center lg:justify-between">
                                        <div class="min-w-0">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="font-medium text-gray-900 dark:text-gray-100">{{ $document->number }}</span>

                                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300">
                                                    {{ $documentTypes[$document->type] ?? $document->type }}
                                                </span>

                                                @if ($document->sent_at !== null)
                                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">
                                                        {{ __('отправлен') }}
                                                    </span>
                                                @endif
                                            </div>

                                            @if ($document->template !== null)
                                                <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $document->template->name }}</div>
                                            @endif
                                        </div>

                                        <div class="flex flex-wrap items-center gap-3 shrink-0">
                                            <a href="{{ route('documents.show', $document) }}" target="_blank"
                                               class="text-sm text-indigo-600 dark:text-indigo-400 hover:underline">
                                                {{ __('Предпросмотр') }}
                                            </a>

                                            <a href="{{ route('documents.pdf', $document) }}"
                                               class="text-sm text-indigo-600 dark:text-indigo-400 hover:underline">
                                                PDF
                                            </a>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
