@php
    // $material — редактируемый материал или null при создании.
    // Остаток после создания меняется только движениями склада (приход/корректировка), поэтому
    // в форме редактирования его нет.
    $isCreate = $material === null;
    // Цена вводится в рублях и уходит в форму копейками (деньги хранятся в копейках, спека §4).
    $priceRub = old('price') !== null ? ((int) old('price')) / 100 : (($material?->price ?? 0) / 100);
    $qty = fn ($value) => rtrim(rtrim(number_format((float) $value, 3, ',', ' '), '0'), ',');
@endphp

<div class="border border-gray-200 dark:border-gray-700 rounded-lg p-4">
    <div class="flex items-start justify-between gap-3">
        <h4 class="font-medium text-gray-900 dark:text-gray-100">
            {{ $isCreate ? __('Новый материал') : $material->name }}
        </h4>

        @if (! $isCreate)
            <a href="{{ route('stock.index') }}"
               class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300 underline">
                {{ __('Закрыть') }}
            </a>
        @endif
    </div>

    <form method="POST" action="{{ $isCreate ? route('materials.store') : route('materials.update', $material) }}"
          class="mt-4" x-data="{ rub: @js($priceRub) }">
        @csrf
        @unless ($isCreate)
            @method('PATCH')
        @endunless

        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <x-input-label for="material-name" :value="__('Наименование')" />
                <x-text-input id="material-name" name="name" class="block mt-1 w-full"
                              :value="old('name', $material?->name)" required autofocus autocomplete="off" />
                <x-input-error :messages="$errors->get('name')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="material-unit" :value="__('Единица')" />
                <x-text-input id="material-unit" name="unit" class="block mt-1 w-full"
                              :value="old('unit', $material?->unit)" required autocomplete="off" placeholder="шт, м, кг" />
                <x-input-error :messages="$errors->get('unit')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="material-price" :value="__('Цена закупки, ₽')" />
                <x-text-input id="material-price" type="number" min="0" step="0.01"
                              x-model.number="rub" class="block mt-1 w-full" />
                {{-- в БД цена хранится копейками --}}
                <input type="hidden" name="price" :value="Math.round((Number(rub) || 0) * 100)">
                <x-input-error :messages="$errors->get('price')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="material-min" :value="__('Минимальный остаток')" />
                <x-text-input id="material-min" name="min_stock_qty" type="number" min="0" step="0.001"
                              class="block mt-1 w-full" :value="old('min_stock_qty', $material === null ? '0' : $qty($material->min_stock_qty))" />
                <x-input-error :messages="$errors->get('min_stock_qty')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="material-lot" :value="__('Размер типового прихода')" />
                <x-text-input id="material-lot" name="lot_size" type="number" min="0" step="0.001"
                              class="block mt-1 w-full" :value="old('lot_size', $material?->lot_size === null ? '' : $qty($material->lot_size))" />
                <x-input-error :messages="$errors->get('lot_size')" class="mt-2" />
            </div>
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-3">
            <x-primary-button>{{ $isCreate ? __('Создать материал') : __('Сохранить') }}</x-primary-button>
            @if ($isCreate)
                <x-secondary-button type="button" @click="creating = false">{{ __('Отмена') }}</x-secondary-button>
            @endif
        </div>
    </form>
</div>
