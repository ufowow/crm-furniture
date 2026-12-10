<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Уведомления') }}
        </h2>
    </x-slot>

    @php
        // Личный кабинет (спека §15.4, §15.5): привязка Telegram и подписки
        // на события. Режимы: instant — сразу, digest — утренняя сводка 09:00.
        $modeLabels = [
            \App\Models\NotificationPref::MODE_INSTANT => 'Сразу',
            \App\Models\NotificationPref::MODE_DIGEST => 'В дайджесте',
            \App\Models\NotificationPref::MODE_OFF => 'Выкл',
        ];
        $linkButtonClass = 'inline-flex items-center px-4 py-2 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-500 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-300 uppercase tracking-widest shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150';
        $selectClass = 'block w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm';
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ session('success') }}
                </div>
            @endif

            @if (session('error'))
                <div class="p-4 bg-red-100 dark:bg-red-900 text-red-800 dark:text-red-200 rounded-lg">
                    {{ session('error') }}
                </div>
            @endif

            @if ($errors->any())
                <div class="p-4 bg-red-100 dark:bg-red-900 text-red-800 dark:text-red-200 rounded-lg">
                    {{ $errors->first() }}
                </div>
            @endif

            {{-- Блок «Telegram» (спека §15.5): одноразовая ссылка живёт 15 минут --}}
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">Telegram</h3>

                    {{-- Журнал отправки (спека §15.7): свои записи; с правом users.manage — вся мастерская --}}
                    <div class="flex items-center gap-2">
                        @if ($canSeeAllJournal)
                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-indigo-100 text-indigo-800 dark:bg-indigo-900 dark:text-indigo-200">
                                {{ __('все мастерские') }}
                            </span>
                        @endif
                        <a href="{{ route('notifications.index') }}" class="{{ $linkButtonClass }}">
                            {{ __('Журнал отправки') }}
                        </a>
                    </div>
                </div>

                @if ($chatId !== null)
                    <p class="mt-3 text-sm text-gray-700 dark:text-gray-300">
                        {{ __('Подключён') }}
                        <span class="text-gray-500 dark:text-gray-400">— chat id: ••• {{ substr($chatId, -4) }}</span>
                    </p>

                    <form method="POST" action="{{ route('telegram.unlink') }}"
                          onsubmit="return confirm('{{ __('Отвязать Telegram? Уведомления больше не будут приходить.') }}')"
                          class="mt-4">
                        @csrf
                        @method('DELETE')
                        <x-danger-button>{{ __('Отвязать') }}</x-danger-button>
                    </form>
                @elseif ($botConfigured)
                    <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Telegram не подключён — уведомления не приходят.') }}
                    </p>

                    <form method="POST" action="{{ route('telegram.link') }}" class="mt-4">
                        @csrf
                        <x-primary-button>{{ __('Подключить Telegram') }}</x-primary-button>
                    </form>
                @else
                    {{-- Бот не настроен: ссылки не будет, сообщаем об этом прямо --}}
                    <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Бот не настроен администратором') }}
                    </p>
                @endif

                {{-- Свежая ссылка приходит флешем после POST /telegram/link --}}
                @if (session('telegram_link_url'))
                    <div class="mt-4 p-4 bg-indigo-50 dark:bg-gray-900 border border-indigo-200 dark:border-gray-700 rounded-lg">
                        <p class="text-sm text-gray-700 dark:text-gray-300">
                            {{ __('Откройте ссылку и нажмите Start в Telegram. Привязка действует 15 минут.') }}
                        </p>
                        <a href="{{ session('telegram_link_url') }}"
                           class="mt-2 inline-block font-medium text-indigo-600 dark:text-indigo-400 underline break-all">
                            {{ session('telegram_link_url') }}
                        </a>
                    </div>
                @endif
            </div>

            {{-- Блок «Подписки» (спека §15.4): режим по каждому событию каталога --}}
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Подписки') }}</h3>

                <form method="POST" action="{{ route('notification-prefs.update') }}" class="mt-4">
                    @csrf
                    @method('PATCH')

                    <div class="overflow-x-auto">
                        <table class="w-full text-sm text-start">
                            <thead>
                                <tr class="text-start text-gray-500 dark:text-gray-400">
                                    <th class="py-2 pe-4 font-medium">{{ __('Событие') }}</th>
                                    <th class="py-2 pe-4 font-medium">{{ __('По умолчанию') }}</th>
                                    <th class="py-2 font-medium">{{ __('Ваш режим') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach ($events as $code => $event)
                                    @php
                                        // Текущий режим: переопределение пользователя или дефолт каталога.
                                        $current = $modes[$code] ?? $event['mode'];
                                    @endphp
                                    <tr>
                                        <td class="py-3 pe-4 text-gray-900 dark:text-gray-100">
                                            {{ \App\Support\NotificationEvents::label($code) }}
                                        </td>
                                        <td class="py-3 pe-4 text-gray-500 dark:text-gray-400">
                                            {{ $modeLabels[$event['mode']] ?? $event['mode'] }}
                                        </td>
                                        <td class="py-3 w-48">
                                            <select name="prefs[{{ $code }}]" class="{{ $selectClass }}">
                                                @foreach ($modeLabels as $mode => $label)
                                                    <option value="{{ $mode }}" @selected($current === $mode)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-4">
                        <x-primary-button>{{ __('Сохранить подписки') }}</x-primary-button>
                    </div>
                </form>

                <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Сразу — сообщение при событии. Дайджест — в утренней сводке 09:00. Выкл — не отправлять.') }}
                    <br>
                    {{ __('С 21:00 до 08:00 сообщения откладываются до утра.') }}
                </p>
            </div>
        </div>
    </div>
</x-app-layout>
