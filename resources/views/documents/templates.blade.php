<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
                {{ __('Шаблоны документов') }}
            </h2>

            <a href="{{ route('documents.index') }}"
               class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300 underline">
                {{ __('К документам') }}
            </a>
        </div>
    </x-slot>

    @php
        // $editing — шаблон, открытый через ?edit=ID (паттерн экрана «Склад»).
        // После ошибки валидации панель создания снова открыта, чтобы были видны ошибки и старый ввод.
        $creating = $canEdit && $editing === null && old('name') !== null && $errors->any();
        $linkButtonClass = 'inline-flex items-center px-4 py-2 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-500 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-300 uppercase tracking-widest shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150';
        $typeBadge = [
            'invoice' => 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900 dark:text-indigo-200',
            'act' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-200',
        ];
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6" x-data="{ creating: @js($creating) }">
            @if (session('success'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ session('success') }}
                </div>
            @endif

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Шаблоны') }}</h3>

                    @if ($canEdit && $editing === null)
                        <x-primary-button type="button" x-show="! creating" @click="creating = true">
                            {{ __('Новый шаблон') }}
                        </x-primary-button>
                    @endif
                </div>

                @if (! $canEdit)
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Правка шаблонов недоступна: нужна генерация документов.') }}
                    </p>
                @endif

                @if ($editing !== null)
                    <div class="mt-4">
                        @include('documents._template-form', ['template' => $editing])
                    </div>
                @elseif ($canEdit)
                    <div x-show="creating" x-cloak class="mt-4">
                        @include('documents._template-form', ['template' => null])
                    </div>
                @endif

                @if ($templates->isEmpty())
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('Шаблонов пока нет') }}</p>
                @else
                    <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($templates as $template)
                            <li class="flex flex-col gap-3 py-3 lg:flex-row lg:items-center lg:justify-between">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-medium text-gray-900 dark:text-gray-100">{{ $template->name }}</span>

                                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap {{ $typeBadge[$template->type] ?? 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300' }}">
                                            {{ $types[$template->type] ?? $template->type }}
                                        </span>

                                        @if ($template->is_default)
                                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300">
                                                {{ __('по умолчанию') }}
                                            </span>
                                        @endif
                                    </div>

                                    {{-- Короткая подсказка о содержимом: теги убираются, остаётся текст --}}
                                    <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400 truncate">
                                        {{ mb_strimwidth(strip_tags($template->body), 0, 90, '…') }}
                                    </div>
                                </div>

                                @if ($canEdit)
                                    <div class="flex flex-wrap items-center gap-2 shrink-0">
                                        <a href="{{ $editing?->id === $template->id ? route('documents.templates.index') : route('documents.templates.index', ['edit' => $template->id]) }}"
                                           class="{{ $linkButtonClass }}">
                                            {{ $editing?->id === $template->id ? __('Закрыть') : __('Изменить') }}
                                        </a>

                                        <form method="POST" action="{{ route('documents.templates.destroy', $template) }}"
                                              onsubmit="return confirm('{{ __('Удалить шаблон «:name»?', ['name' => $template->name]) }}')">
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
