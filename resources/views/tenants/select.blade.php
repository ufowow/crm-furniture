<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Выбор мастерской') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('invite_url'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ __('Ссылка-приглашение для сотрудника:') }}
                    <a href="{{ session('invite_url') }}" class="underline break-all">{{ session('invite_url') }}</a>
                </div>
            @endif

            <form method="POST" action="{{ route('tenant.invitations.store') }}"
                  class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                @csrf

                <div class="flex flex-col sm:flex-row sm:items-end gap-4">
                    <div class="flex-1">
                        <x-input-label for="email" :value="__('Пригласить сотрудника (email)')" />
                        <x-text-input id="email" name="email" type="email" class="block mt-1 w-full" :value="old('email')" autocomplete="off" />
                        <x-input-error :messages="$errors->get('email')" class="mt-2" />
                    </div>
                    <div class="flex-1">
                        <x-input-label for="phone" :value="__('или телефон')" />
                        <x-text-input id="phone" name="phone" class="block mt-1 w-full" :value="old('phone')" autocomplete="off" />
                        <x-input-error :messages="$errors->get('phone')" class="mt-2" />
                    </div>
                    <x-primary-button>{{ __('Пригласить') }}</x-primary-button>
                </div>
            </form>

            @foreach ($memberships as $membership)
                <div class="flex items-center justify-between p-4 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                    <span class="text-gray-900 dark:text-gray-100">{{ $membership->tenant?->name ?? __('Мастерская удалена') }}</span>
                    @if ($membership->tenant)
                        <form method="POST" action="{{ route('tenant.switch', $membership->tenant) }}">
                            @csrf
                            <x-primary-button>{{ __('Выбрать') }}</x-primary-button>
                        </form>
                    @endif
                </div>
            @endforeach

            <div>
                <a href="{{ route('tenants.create') }}" class="underline text-sm text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-100">
                    {{ __('Создать мастерскую') }}
                </a>
            </div>
        </div>
    </div>
</x-app-layout>
