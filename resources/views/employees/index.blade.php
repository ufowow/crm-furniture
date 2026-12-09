<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Сотрудники') }}
        </h2>
    </x-slot>

    @php
        $selectClass = 'block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm';
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ session('success') }}
                </div>
            @endif

            @if (session('invite_url'))
                <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg border border-green-200 dark:border-green-700"
                     x-data="{ url: @js(session('invite_url')), copied: false }">
                    <p class="font-medium text-gray-900 dark:text-gray-100">
                        {{ __('Приглашение создано. Отправьте сотруднику эту ссылку — по ней он задаст пароль и войдёт:') }}
                    </p>
                    <a href="{{ session('invite_url') }}"
                       class="mt-1 block break-all text-sm text-indigo-600 dark:text-indigo-400 underline">
                        {{ session('invite_url') }}
                    </a>
                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        <x-secondary-button type="button" @click="navigator.clipboard.writeText(url); copied = true">
                            {{ __('Скопировать') }}
                        </x-secondary-button>
                        <span x-show="copied" x-cloak class="text-sm text-green-700 dark:text-green-300">
                            {{ __('Ссылка скопирована') }}
                        </span>
                    </div>
                </div>
            @endif

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Пригласить сотрудника') }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Достаточно указать email или телефон — роль можно назначить позже, а можно сразу.') }}
                </p>

                <form method="POST" action="{{ route('tenant.invitations.store') }}" class="mt-4">
                    @csrf

                    <div class="grid gap-4 sm:grid-cols-3">
                        <div>
                            <x-input-label for="invite-email" :value="__('Email')" />
                            <x-text-input id="invite-email" name="email" type="email" class="block mt-1 w-full" :value="old('email')" autocomplete="off" />
                            <x-input-error :messages="$errors->get('email')" class="mt-2" />
                        </div>

                        <div>
                            <x-input-label for="invite-phone" :value="__('или телефон')" />
                            <x-text-input id="invite-phone" name="phone" class="block mt-1 w-full" :value="old('phone')" autocomplete="off" />
                            <x-input-error :messages="$errors->get('phone')" class="mt-2" />
                        </div>

                        <div>
                            <x-input-label for="invite-role" :value="__('Роль')" />
                            <select id="invite-role" name="role_id" class="{{ $selectClass }}">
                                <option value="">{{ __('Без роли (назначить позже)') }}</option>
                                @foreach ($roles as $role)
                                    <option value="{{ $role->id }}" @selected(old('role_id') == $role->id)>{{ $role->name }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('role_id')" class="mt-2" />
                        </div>
                    </div>

                    <div class="mt-4">
                        <x-primary-button>{{ __('Пригласить') }}</x-primary-button>
                    </div>
                </form>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Состав мастерской') }}</h3>

                <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach ($memberships as $membership)
                        <li class="flex flex-col gap-3 py-4 lg:flex-row lg:items-center lg:justify-between">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium text-gray-900 dark:text-gray-100">
                                        {{ $membership->user?->name ?: __('Имя не указано') }}
                                    </span>
                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium
                                                 {{ $membership->status === \App\Models\Membership::STATUS_ACTIVE
                                                     ? 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200'
                                                     : 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200' }}">
                                        {{ $membership->status === \App\Models\Membership::STATUS_ACTIVE ? __('Активен') : __('Приглашён') }}
                                    </span>
                                </div>
                                <div class="mt-1 truncate text-xs text-gray-500 dark:text-gray-400">
                                    {{ $membership->user?->email ?: $membership->user?->phone }}
                                </div>
                            </div>

                            <form method="POST" action="{{ route('employees.update', $membership) }}"
                                  class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-3">
                                @csrf
                                @method('PATCH')

                                <div>
                                    <x-input-label for="role-{{ $membership->id }}" :value="__('Роль')" />
                                    <select id="role-{{ $membership->id }}" name="role_id" class="{{ $selectClass }} sm:w-56">
                                        <option value="">{{ __('Без роли') }}</option>
                                        @foreach ($roles as $role)
                                            <option value="{{ $role->id }}" @selected($membership->role_id === $role->id)>{{ $role->name }}</option>
                                        @endforeach
                                    </select>
                                    <x-input-error :messages="$errors->get('role_id')" class="mt-2" />
                                </div>

                                <x-primary-button class="sm:mt-5">{{ __('Сохранить') }}</x-primary-button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>
</x-app-layout>
