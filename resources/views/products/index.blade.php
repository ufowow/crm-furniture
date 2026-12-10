<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ term('product', 'Изделия') }}
        </h2>
    </x-slot>

    @php
        // Деньги приходят из JSON копейками (спека §4) — делим на 100 для показа.
        $money = fn ($kopecks) => number_format(((int) $kopecks) / 100, 2, ',', ' ') . ' ₽';
        // $editing — представленное изделие через ?edit=ID; createMode задаётся ?create=1 (из контроллера).
        // После ошибки валидации карточка снова открыта, чтобы были видны ошибки и старый ввод.
        $creating = $createMode || ($editing === null && old('name') !== null && $errors->any());
        // Понятие отрасли (спека §4.4).
        $productTerm = term('product', 'Изделие');
        $linkButtonClass = 'inline-flex items-center px-4 py-2 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-500 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-300 uppercase tracking-widest shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150';
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ session('success') }}
                </div>
            @endif

            @if ($editing !== null)
                @include('products._editor', ['product' => $editing, 'fieldDefs' => $fieldDefs])
            @elseif ($canEdit && $creating)
                @include('products._editor', ['product' => null, 'fieldDefs' => $fieldDefs])
            @endif

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="flex items-center justify-between gap-3">
                    <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">
                        {{ term('product', 'Изделия') }} {{ __('мастерской') }}
                    </h3>

                    @if ($canEdit && $editing === null && ! $creating)
                        <a href="{{ route('products.index', ['create' => 1]) }}" class="{{ $linkButtonClass }}">
                            {{ __('Добавить') }} {{ mb_lcfirst($productTerm) }}
                        </a>
                    @endif
                </div>

                @if (empty($items))
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('Изделий пока нет') }}</p>
                @else
                    <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($items as $item)
                            <li class="flex flex-col gap-3 py-4 lg:flex-row lg:items-center lg:justify-between">
                                <div class="flex min-w-0 items-center gap-3">
                                    @if ($item['photo_url'])
                                        <img src="{{ $item['photo_url'] }}" alt="{{ $item['name'] }}"
                                             class="h-12 w-12 shrink-0 rounded-md border border-gray-200 dark:border-gray-700 object-cover" />
                                    @else
                                        <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-md border border-dashed border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-900 text-gray-400">
                                            <x-nav-icon name="products" class="h-5 w-5" />
                                        </div>
                                    @endif

                                    <div class="min-w-0">
                                        <span class="font-medium text-gray-900 dark:text-gray-100">{{ $item['name'] }}</span>
                                        <div class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">{{ $money($item['price']) }}</div>
                                    </div>
                                </div>

                                @if ($canEdit)
                                    <div class="flex flex-wrap items-center gap-2">
                                        <a href="{{ $editing !== null && $editing['id'] === $item['id'] ? route('products.index') : route('products.index', ['edit' => $item['id']]) }}"
                                           class="{{ $linkButtonClass }}">
                                            {{ $editing !== null && $editing['id'] === $item['id'] ? __('Закрыть') : __('Изменить') }}
                                        </a>

                                        <form method="POST" action="{{ route('products.destroy', $item['id']) }}"
                                              onsubmit="return confirm('{{ __('Удалить :what «:name»?', ['what' => mb_lcfirst($productTerm), 'name' => $item['name']]) }}')">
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
