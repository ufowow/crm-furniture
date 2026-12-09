<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
                {{ __('Документы') }}
            </h2>

            {{-- Управление шаблонами (documents.generate) доступно ссылкой отсюда, отдельного пункта меню нет --}}
            <a href="{{ route('documents.templates.index') }}"
               class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300 underline">
                {{ __('Шаблоны') }}
            </a>
        </div>
    </x-slot>

    @php
        // Документы приходят презентованными массивами (DocumentController::present):
        // даты — ISO-строки, деньги в документ не входят, поэтому скрытий по правам не нужно.
        $date = fn (?string $value) => $value === null ? '—' : date('d.m.Y H:i', strtotime($value));
        $typeBadge = [
            'invoice' => 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900 dark:text-indigo-200',
            'act' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-200',
        ];
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ session('success') }}
                </div>
            @endif

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                {{-- Фильтр по заказу: ссылка с карточки приходит с ?order_id, сброс ведёт ко всем документам --}}
                @if ($order !== null)
                    <div class="mb-4 flex flex-wrap items-center gap-2">
                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300">
                            {{ __('Заказ :number', ['number' => $order->number]) }}
                        </span>

                        <a href="{{ route('documents.index') }}"
                           class="text-xs text-gray-500 dark:text-gray-400 underline hover:text-gray-700 dark:hover:text-gray-300">
                            {{ __('Сбросить') }}
                        </a>
                    </div>
                @endif

                @if (empty($documents))
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Документов пока нет') }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-left text-xs text-gray-500 dark:text-gray-400">
                                    <th class="py-2 pr-4 font-medium">{{ __('Номер') }}</th>
                                    <th class="py-2 pr-4 font-medium">{{ __('Тип') }}</th>
                                    <th class="py-2 pr-4 font-medium">{{ __('Заказ') }}</th>
                                    <th class="py-2 pr-4 font-medium">{{ __('Клиент') }}</th>
                                    <th class="py-2 pr-4 font-medium">{{ __('Создан') }}</th>
                                    <th class="py-2 pr-4 font-medium">{{ __('Отправлен') }}</th>
                                    <th class="py-2 font-medium text-right">{{ __('Действия') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach ($documents as $document)
                                    <tr class="text-gray-800 dark:text-gray-200 align-top">
                                        <td class="py-3 pr-4 whitespace-nowrap font-medium">{{ $document['number'] }}</td>
                                        <td class="py-3 pr-4">
                                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap {{ $typeBadge[$document['type']] ?? 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300' }}">
                                                {{ $types[$document['type']] ?? $document['type'] }}
                                            </span>
                                        </td>
                                        <td class="py-3 pr-4">
                                            <a href="{{ route('orders.show', $document['order_id']) }}"
                                               class="text-indigo-600 dark:text-indigo-400 hover:underline">
                                                {{ __('Заказ :number', ['number' => $document['order_number']]) }}
                                            </a>
                                        </td>
                                        <td class="py-3 pr-4">{{ $document['client_name'] ?? __('без клиента') }}</td>
                                        <td class="py-3 pr-4 whitespace-nowrap">{{ $date($document['generated_at']) }}</td>
                                        <td class="py-3 pr-4 whitespace-nowrap">
                                            @if ($document['sent_at'] !== null)
                                                <span class="text-green-700 dark:text-green-400">{{ __('отправлен') }}</span>
                                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $date($document['sent_at']) }}</span>
                                            @else
                                                <span class="text-gray-500 dark:text-gray-400">{{ __('не отправлен') }}</span>
                                            @endif
                                        </td>
                                        <td class="py-3">
                                            <div class="flex flex-wrap items-center justify-end gap-2">
                                                {{-- Предпросмотр — готовый HTML шаблона, без вёрстки экранов (спека §8.5) --}}
                                                <a href="{{ route('documents.show', $document['id']) }}" target="_blank"
                                                   class="text-indigo-600 dark:text-indigo-400 hover:underline whitespace-nowrap">
                                                    {{ __('Предпросмотр') }}
                                                </a>

                                                <a href="{{ route('documents.pdf', $document['id']) }}"
                                                   class="text-indigo-600 dark:text-indigo-400 hover:underline whitespace-nowrap">
                                                    PDF
                                                </a>

                                                @if ($canSend && $document['sent_at'] === null)
                                                    <form method="POST" action="{{ route('documents.send', $document['id']) }}">
                                                        @csrf
                                                        <x-secondary-button>{{ __('Отправить') }}</x-secondary-button>
                                                    </form>
                                                @endif

                                                <form method="POST" action="{{ route('documents.destroy', $document['id']) }}"
                                                      onsubmit="return confirm('{{ __('Удалить документ «:number»?', ['number' => $document['number']]) }}')">
                                                    @csrf
                                                    @method('DELETE')
                                                    <x-danger-button>{{ __('Удалить') }}</x-danger-button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
