@php
    // $operation — редактируемая операция или null при создании.
    // Цена вводится в рублях и уходит в форму копейками (деньги хранятся в копейках, спека §4).
    $isCreate = $operation === null;
    $priceRub = old('price') !== null ? ((int) old('price')) / 100 : (($operation?->price ?? 0) / 100);
    $kind = old('kind', $operation?->kind ?? 'internal');
@endphp

<div class="border border-gray-200 dark:border-gray-700 rounded-lg p-4">
    <div class="flex items-start justify-between gap-3">
        <h4 class="font-medium text-gray-900 dark:text-gray-100">
            {{ $isCreate ? __('Новая операция') : $operation->name }}
        </h4>

        @if (! $isCreate)
            <a href="{{ route('operations.index') }}"
               class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300 underline">
                {{ __('Закрыть') }}
            </a>
        @endif
    </div>

    <form method="POST" action="{{ $isCreate ? route('operations.store') : route('operations.update', $operation) }}"
          class="mt-4" x-data="{ rub: @js($priceRub) }">
        @csrf
        @unless ($isCreate)
            @method('PATCH')
        @endunless

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <x-input-label for="operation-name" :value="__('Наименование')" />
                <x-text-input id="operation-name" name="name" class="block mt-1 w-full"
                              :value="old('name', $operation?->name)" required autofocus autocomplete="off" />
                <x-input-error :messages="$errors->get('name')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="operation-unit" :value="__('Единица')" />
                <x-text-input id="operation-unit" name="unit" class="block mt-1 w-full"
                              :value="old('unit', $operation?->unit)" required autocomplete="off" placeholder="ч, изделие, м², см реза" />
                <x-input-error :messages="$errors->get('unit')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="operation-price" :value="__('Цена за единицу, ₽')" />
                <x-text-input id="operation-price" type="number" min="0" step="0.01"
                              x-model.number="rub" class="block mt-1 w-full" />
                {{-- в БД цена хранится копейками --}}
                <input type="hidden" name="price" :value="Math.round((Number(rub) || 0) * 100)">
                <x-input-error :messages="$errors->get('price')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="operation-kind" :value="__('Тип')" />
                <select id="operation-kind" name="kind"
                        class="block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm">
                    <option value="internal" @selected($kind === 'internal')>{{ __('Свои работы') }}</option>
                    <option value="external" @selected($kind === 'external')>{{ __('Подрядчик') }}</option>
                </select>
                <x-input-error :messages="$errors->get('kind')" class="mt-2" />
            </div>

            <div class="sm:col-span-2">
                <x-input-label for="operation-note" :value="__('Заметка (необязательно)')" />
                <x-text-input id="operation-note" name="note" class="block mt-1 w-full"
                              :value="old('note', $operation?->note)" autocomplete="off" placeholder="кто подрядчик, условия" />
                <x-input-error :messages="$errors->get('note')" class="mt-2" />
            </div>
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-3">
            <x-primary-button>{{ $isCreate ? __('Создать операцию') : __('Сохранить') }}</x-primary-button>
            @if ($isCreate)
                <x-secondary-button type="button" @click="creating = false">{{ __('Отмена') }}</x-secondary-button>
            @endif
        </div>
    </form>
</div>
