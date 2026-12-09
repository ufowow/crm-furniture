@php
    // $template — правимый шаблон или null при создании (паттерн формы материала «Склада»).
    // $types — словарь «ключ типа → название» из контроллера.
    $isCreate = $template === null;
    $selectClass = 'block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm';
@endphp

<div class="border border-gray-200 dark:border-gray-700 rounded-lg p-4">
    <div class="flex items-start justify-between gap-3">
        <h4 class="font-medium text-gray-900 dark:text-gray-100">
            {{ $isCreate ? __('Новый шаблон') : $template->name }}
        </h4>

        @if (! $isCreate)
            <a href="{{ route('documents.templates.index') }}"
               class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300 underline">
                {{ __('Закрыть') }}
            </a>
        @endif
    </div>

    <form method="POST" action="{{ $isCreate ? route('documents.templates.store') : route('documents.templates.update', $template) }}"
          class="mt-4">
        @csrf
        @unless ($isCreate)
            @method('PATCH')
        @endunless

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <x-input-label for="template-name" :value="__('Название')" />
                <x-text-input id="template-name" name="name" class="block mt-1 w-full" required autofocus autocomplete="off"
                              :value="old('name', $template?->name)" />
                <x-input-error :messages="$errors->get('name')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="template-type" :value="__('Тип')" />
                <select id="template-type" name="type" class="{{ $selectClass }}">
                    @foreach ($types as $key => $label)
                        <option value="{{ $key }}" @selected((string) old('type', $template?->type) === $key)>
                            {{ $label }}
                        </option>
                    @endforeach
                </select>
                <x-input-error :messages="$errors->get('type')" class="mt-2" />
            </div>
        </div>

        <div class="mt-4">
            <x-input-label for="template-body" :value="__('HTML шаблона')" />
            <textarea id="template-body" name="body" rows="12" required
                      class="block mt-1 w-full font-mono text-xs border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm">{{ old('body', $template?->body) }}</textarea>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                {{ __('Плейсхолдеры подставляются при генерации: order.number, client.name, order.total, items.rows — образец в шаблонах по умолчанию.') }}
            </p>
            <x-input-error :messages="$errors->get('body')" class="mt-2" />
        </div>

        <label class="mt-4 flex items-start gap-2 text-sm text-gray-600 dark:text-gray-300">
            <input type="checkbox" name="is_default" value="1"
                   @checked((bool) old('is_default', $template?->is_default))
                   class="mt-0.5 rounded border-gray-300 dark:border-gray-700 text-indigo-600 dark:bg-gray-900 focus:ring-indigo-500" />
            <span>
                {{ __('Шаблон по умолчанию') }}
                <span class="block text-xs text-gray-500 dark:text-gray-400">
                    {{ __('используется триггером «Отгружен» для акта') }}
                </span>
            </span>
        </label>

        <div class="mt-4 flex flex-wrap items-center gap-3">
            <x-primary-button>{{ $isCreate ? __('Создать шаблон') : __('Сохранить') }}</x-primary-button>

            @if ($isCreate)
                <x-secondary-button type="button" @click="creating = false">{{ __('Отмена') }}</x-secondary-button>
            @endif
        </div>
    </form>
</div>
