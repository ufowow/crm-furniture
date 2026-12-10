<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Клиенты') }}
        </h2>
    </x-slot>

    @php
        // $editing — клиент, открытый через ?edit=ID; без clients.edit весь экран только для чтения.
        // После ошибки валидации панель создания снова открыта, чтобы были видны ошибки и старый ввод.
        $creating = $editing === null && old('name') !== null && $errors->any();
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6" x-data="{ creating: @js($creating) }">
            @if (session('success'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ session('success') }}
                </div>
            @endif

            @if ($editing !== null)
                @include('clients._form', ['client' => $editing, 'fieldDefs' => $fieldDefs])
            @elseif ($canEdit)
                <div x-show="creating" x-cloak>
                    @include('clients._form', ['client' => null, 'fieldDefs' => $fieldDefs])
                </div>
            @endif

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="flex items-center justify-between gap-3">
                    <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Клиенты мастерской') }}</h3>

                    @if ($canEdit && $editing === null)
                        <x-primary-button type="button" x-show="! creating" @click="creating = true">
                            {{ __('Добавить') }}
                        </x-primary-button>
                    @endif
                </div>

                @if ($clients->isEmpty())
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('Клиентов пока нет') }}</p>
                @else
                    <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($clients as $client)
                            <li class="flex flex-col gap-3 py-4 lg:flex-row lg:items-center lg:justify-between">
                                <div class="min-w-0">
                                    <span class="font-medium text-gray-900 dark:text-gray-100">{{ $client->name }}</span>
                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        <span>{{ $client->phone ?: __('телефон не указан') }}</span>
                                        @if ($client->email)
                                            <span class="mx-1">·</span>
                                            <span>{{ $client->email }}</span>
                                        @endif
                                    </div>
                                </div>

                                @if ($canEdit)
                                    <div class="flex flex-wrap items-center gap-2">
                                        <a href="{{ route('clients.index', ['edit' => $client->id]) }}"
                                           class="inline-flex items-center px-4 py-2 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-500 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-300 uppercase tracking-widest shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150">
                                            {{ __('Изменить') }}
                                        </a>

                                        <form method="POST" action="{{ route('clients.destroy', $client) }}"
                                              onsubmit="return confirm('{{ __('Удалить клиента «:name»?', ['name' => $client->name]) }}')">
                                            @csrf
                                            @method('DELETE')
                                            <x-danger-button>{{ __('Удалить') }}</x-danger-button>
                                        </form>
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
