@php
    // $role — редактируемая роль или null при создании; $editable — форма или просмотр.
    $isCreate = $role === null;
    $scopes = $role?->permissions() ?? [];
    $permissionsByModule = collect($definitions)->groupBy('module');
    $scopeLabel = fn (?string $scope) => match ($scope) {
        'all' => __('Все'),
        'own' => __('Только свои'),
        default => __('Нет'),
    };
    $badgeClass = 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900 dark:text-indigo-200';
    $mutedBadgeClass = 'bg-gray-100 text-gray-500 dark:bg-gray-700 dark:text-gray-400';
@endphp

<div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
        <div>
            <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">
                {{ $isCreate ? __('Новая роль') : $role->name }}
            </h3>

            @if (! $isCreate)
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    @foreach ($roleBadges($role) as $badge)
                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $badge['class'] }}">{{ $badge['label'] }}</span>
                    @endforeach
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Прав: :n', ['n' => $role->rolePermissions->count()]) }}</span>
                </div>
            @endif
        </div>

        @if (! $isCreate)
            <a href="{{ route('roles.index') }}"
               class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300 underline">
                {{ __('Закрыть') }}
            </a>
        @endif
    </div>

    @if (! $editable)
        <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">
            {{ $role->is_owner
                ? __('Роль владельца всегда имеет все права и не изменяется.')
                : __('Системный пресет доступен только для просмотра — создайте копию, чтобы менять права.') }}
        </p>
    @endif

    @if ($editable)
        <form method="POST" action="{{ $isCreate ? route('roles.store') : route('roles.update', $role) }}" class="mt-6">
            @csrf
            @unless ($isCreate)
                @method('PATCH')
            @endunless

            <div class="max-w-xl">
                <x-input-label for="role-name" :value="__('Название роли')" />
                <x-text-input id="role-name" name="name" class="block mt-1 w-full" :value="old('name', $role?->name)" required autofocus autocomplete="off" />
                <x-input-error :messages="$errors->get('name')" class="mt-2" />
            </div>

            <div class="mt-6 space-y-8">
                @foreach ($modules as $moduleKey => $moduleLabel)
                    <section>
                        <h4 class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ $moduleLabel }}</h4>

                        <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($permissionsByModule->get($moduleKey, []) as $permission)
                                @php($scope = $scopes[$permission['code']] ?? null)
                                <li class="flex flex-col gap-2 py-2.5 sm:flex-row sm:items-center sm:justify-between">
                                    <label class="flex flex-1 items-start gap-3">
                                        <input type="checkbox" name="granted[{{ $permission['code'] }}]" value="1"
                                               class="mt-0.5 rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500 dark:border-gray-700 dark:bg-gray-900 dark:focus:ring-indigo-600"
                                               @checked($scope !== null)>
                                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ $permission['description'] }}</span>
                                    </label>

                                    @if ($permission['supports_own_scope'])
                                        <div class="flex items-center gap-4 sm:w-72">
                                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Область') }}</span>
                                            <label class="flex items-center gap-1.5 text-sm text-gray-600 dark:text-gray-300">
                                                <input type="radio" name="permissions[{{ $permission['code'] }}]" value="all"
                                                       class="border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500 dark:border-gray-700 dark:bg-gray-900 dark:focus:ring-indigo-600"
                                                       @checked($scope !== 'own')>
                                                {{ __('Все') }}
                                            </label>
                                            <label class="flex items-center gap-1.5 text-sm text-gray-600 dark:text-gray-300">
                                                <input type="radio" name="permissions[{{ $permission['code'] }}]" value="own"
                                                       class="border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500 dark:border-gray-700 dark:bg-gray-900 dark:focus:ring-indigo-600"
                                                       @checked($scope === 'own')>
                                                {{ __('Только свои') }}
                                            </label>
                                        </div>
                                    @endif
                                </li>
                                @foreach ($errors->get('permissions.'.$permission['code']) as $permissionError)
                                    <li class="-mt-1 text-sm text-red-600 dark:text-red-400">{{ $permissionError }}</li>
                                @endforeach
                            @endforeach
                        </ul>
                    </section>
                @endforeach
            </div>

            <div class="mt-6 flex flex-wrap items-center gap-3">
                <x-primary-button>{{ $isCreate ? __('Создать роль') : __('Сохранить') }}</x-primary-button>
                @if ($isCreate)
                    <x-secondary-button type="button" @click="creating = false">{{ __('Отмена') }}</x-secondary-button>
                @else
                    <a href="{{ route('roles.index') }}" class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300 underline">
                        {{ __('Не сохранять') }}
                    </a>
                @endif
            </div>
        </form>
    @else
        <div class="mt-6 space-y-8">
            @foreach ($modules as $moduleKey => $moduleLabel)
                <section>
                    <h4 class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ $moduleLabel }}</h4>

                    <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($permissionsByModule->get($moduleKey, []) as $permission)
                            @php($scope = $scopes[$permission['code']] ?? null)
                            <li class="flex items-center justify-between gap-4 py-2.5">
                                <span class="text-sm text-gray-800 dark:text-gray-200">{{ $permission['description'] }}</span>
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $scope !== null ? $badgeClass : $mutedBadgeClass }}">
                                    {{ $scopeLabel($scope) }}
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
    @endif
</div>
