<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Создать мастерскую') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <form method="POST" action="{{ route('tenants.store') }}" class="max-w-xl">
                    @csrf

                    <div>
                        <x-input-label for="name" :value="__('Название мастерской')" />
                        <x-text-input id="name" name="name" class="block mt-1 w-full" :value="old('name')" required autofocus autocomplete="off" />
                        <x-input-error :messages="$errors->get('name')" class="mt-2" />
                    </div>

                    <div class="mt-4">
                        <x-input-label for="industry_preset" :value="__('Отрасль')" />
                        <select id="industry_preset" name="industry_preset"
                                class="block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm">
                            <option value="">{{ __('Не выбрано') }}</option>
                            @foreach (\App\Models\Tenant::INDUSTRY_PRESETS as $key => $label)
                                <option value="{{ $key }}" @selected(old('industry_preset') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('industry_preset')" class="mt-2" />
                    </div>

                    <div class="flex items-center gap-4 mt-4">
                        <x-primary-button>{{ __('Создать') }}</x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
