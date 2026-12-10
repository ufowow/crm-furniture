<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Журнал отправки') }}
        </h2>
    </x-slot>

    @php
        // Журнал уведомлений (спека §15.7): видно, почему сообщение не пришло.
        // Статусы: sent — ушло, pending — ждёт, failed — ошибка, skipped — не
        // положено получателю (нет права или подписка «Выкл»).
        $statusLabels = [
            \App\Models\Notification::STATUS_SENT => ['Отправлено', 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200'],
            \App\Models\Notification::STATUS_PENDING => ['Ожидает', 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300'],
            \App\Models\Notification::STATUS_FAILED => ['Ошибка', 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200'],
            \App\Models\Notification::STATUS_SKIPPED => ['Пропущено', 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200'],
        ];
        $format = fn (?\Illuminate\Support\Carbon $date) => $date?->format('d.m.Y H:i') ?? '—';
        $linkButtonClass = 'inline-flex items-center px-4 py-2 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-500 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-300 uppercase tracking-widest shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150';
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">
                        {{ __('Последние :count записей', ['count' => $records->count()]) }}
                    </h3>

                    <a href="{{ route('notification-prefs.index') }}" class="{{ $linkButtonClass }}">
                        {{ __('Подписки') }}
                    </a>
                </div>

                @if ($canSeeAll)
                    {{-- Журнал всей мастерской — только для администраторов (users.manage) --}}
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Все мастерские') }}</p>
                @endif

                @if ($records->isEmpty())
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('Уведомлений пока нет') }}</p>
                @else
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-start text-gray-500 dark:text-gray-400">
                                    <th class="py-2 pe-4 font-medium">{{ __('Событие') }}</th>
                                    @if ($canSeeAll)
                                        <th class="py-2 pe-4 font-medium">{{ __('Получатель') }}</th>
                                    @endif
                                    <th class="py-2 pe-4 font-medium">{{ __('Статус') }}</th>
                                    <th class="py-2 pe-4 font-medium">{{ __('Запланировано') }}</th>
                                    <th class="py-2 pe-4 font-medium">{{ __('Время отправки') }}</th>
                                    <th class="py-2 pe-4 font-medium">{{ __('Попытки') }}</th>
                                    <th class="py-2 font-medium">{{ __('Последняя ошибка') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach ($records as $record)
                                    @php
                                        [$statusLabel, $statusClass] = $statusLabels[$record->status] ?? [$record->status, 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300'];
                                        // Полная ошибка — в подсказке, в ячейке только первые ~100 символов.
                                        $error = \Illuminate\Support\Str::limit($record->last_error ?? '', 100);
                                    @endphp
                                    <tr>
                                        <td class="py-3 pe-4 text-gray-900 dark:text-gray-100">
                                            {{ \App\Support\NotificationEvents::label($record->event_code) }}
                                        </td>
                                        @if ($canSeeAll)
                                            <td class="py-3 pe-4 text-gray-700 dark:text-gray-300">
                                                {{ $record->user?->name ?? '—' }}
                                            </td>
                                        @endif
                                        <td class="py-3 pe-4">
                                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $statusClass }}">
                                                {{ $statusLabel }}
                                            </span>
                                        </td>
                                        <td class="py-3 pe-4 text-gray-500 dark:text-gray-400">{{ $format($record->scheduled_at) }}</td>
                                        <td class="py-3 pe-4 text-gray-500 dark:text-gray-400">{{ $format($record->sent_at) }}</td>
                                        <td class="py-3 pe-4 text-gray-500 dark:text-gray-400">{{ $record->attempts }}</td>
                                        <td class="py-3 text-gray-500 dark:text-gray-400" title="{{ $record->last_error }}">
                                            {{ $error ?: '—' }}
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
