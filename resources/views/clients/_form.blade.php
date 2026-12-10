@php
    // $client — редактируемый клиент или null при создании.
    $isCreate = $client === null;
@endphp

<div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
    <div class="flex items-start justify-between gap-3">
        <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">
            {{ $isCreate ? __('Новый клиент') : $client->name }}
        </h3>

        @if (! $isCreate)
            <a href="{{ route('clients.index') }}"
               class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300 underline">
                {{ __('Закрыть') }}
            </a>
        @endif
    </div>

    <form method="POST" action="{{ $isCreate ? route('clients.store') : route('clients.update', $client) }}" class="mt-4">
        @csrf
        @unless ($isCreate)
            @method('PATCH')
        @endunless

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <x-input-label for="client-name" :value="__('Имя')" />
                <x-text-input id="client-name" name="name" class="block mt-1 w-full"
                              :value="old('name', $client?->name)" required autofocus autocomplete="off" />
                <x-input-error :messages="$errors->get('name')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="client-phone" :value="__('Телефон')" />
                <x-text-input id="client-phone" name="phone" type="tel" class="block mt-1 w-full"
                              :value="old('phone', $client?->phone)" autocomplete="off" placeholder="+7 900 000-00-00" />
                <x-input-error :messages="$errors->get('phone')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="client-email" :value="__('Email')" />
                <x-text-input id="client-email" name="email" type="email" class="block mt-1 w-full"
                              :value="old('email', $client?->email)" autocomplete="off" />
                <x-input-error :messages="$errors->get('email')" class="mt-2" />
            </div>

            <div class="sm:col-span-2">
                <x-input-label for="client-note" :value="__('Заметка')" />
                <textarea id="client-note" name="note" rows="2"
                          class="block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm">{{ old('note', $client?->note) }}</textarea>
                <x-input-error :messages="$errors->get('note')" class="mt-2" />
            </div>
        </div>

        {{-- Свои поля клиента (спека §4.4) --}}
        @if ($fieldDefs->isNotEmpty())
            <div class="mt-4 border-t border-gray-100 dark:border-gray-700 pt-4">
                <h4 class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Свои поля') }}</h4>
                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <x-custom-field-inputs :defs="$fieldDefs" :values="$client?->custom_fields ?? []" />
                </div>
            </div>
        @endif

        <div class="mt-4 flex flex-wrap items-center gap-3">
            <x-primary-button>{{ $isCreate ? __('Создать клиента') : __('Сохранить') }}</x-primary-button>
            @if ($isCreate)
                <x-secondary-button type="button" @click="creating = false">{{ __('Отмена') }}</x-secondary-button>
            @endif
        </div>
    </form>
</div>
