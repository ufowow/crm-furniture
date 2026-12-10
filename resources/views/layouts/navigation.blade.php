@php
    // Понятия отрасли (спека §4.4): пользовательское слово показывается как есть,
    // без склонений; запасной вариант — множественное число для пункта меню.
    $navItems = [
        ['key' => 'orders', 'label' => term('order', 'Заказы'), 'href' => route('orders.index'), 'active' => request()->routeIs('orders.index') || request()->routeIs('orders.show')],
        ['key' => 'tasks', 'label' => 'Задания', 'href' => route('tasks.index'), 'active' => request()->routeIs('tasks.index')],
        ['key' => 'clients', 'label' => 'Клиенты', 'href' => route('clients.index'), 'active' => request()->routeIs('clients.index')],
        ['key' => 'products', 'label' => term('product', 'Изделия'), 'href' => route('products.index'), 'active' => request()->routeIs('products.index')],
        ['key' => 'stock', 'label' => 'Склад', 'href' => route('stock.index'), 'active' => request()->routeIs('stock.index') || request()->routeIs('materials.index')],
        // Операции техкарты (дополнение №1 §1): пункт виден только с правом operations.view.
        ...(Auth::user()?->can('operations.view') ? [['key' => 'operations', 'label' => 'Операции', 'href' => route('operations.index'), 'active' => request()->routeIs('operations.index')]] : []),
        ['key' => 'reports', 'label' => 'Прибыль', 'href' => route('reports.index'), 'active' => request()->routeIs('reports.*')],
        ['key' => 'documents', 'label' => 'Документы', 'href' => route('documents.index'), 'active' => request()->routeIs('documents.*')],
        ['key' => 'team', 'label' => 'Сотрудники', 'href' => route('employees.index'), 'active' => request()->routeIs('employees.index')],
        ['key' => 'roles', 'label' => 'Роли', 'href' => route('roles.index'), 'active' => request()->routeIs('roles.index')],
        // Настройки мастерской (спека §8.7): пункт виден только с правом settings.manage.
        ...(Auth::user()?->can('settings.manage') ? [['key' => 'settings', 'label' => 'Настройки', 'href' => route('settings.edit'), 'active' => request()->routeIs('settings.*')]] : []),
    ];
    // Явный список ключей (не срез): «Клиенты» не вытесняет «Документы» из мобильного меню.
    $mobileItems = array_values(array_filter(
        $navItems,
        fn (array $item) => in_array($item['key'], ['orders', 'products', 'stock', 'reports', 'documents'], true),
    ));
@endphp

<!-- Mobile top bar -->
<div class="lg:hidden sticky top-0 z-30 bg-white dark:bg-gray-800 border-b border-gray-100 dark:border-gray-700">
    <div class="flex justify-between h-14 px-4">
        <div class="flex items-center">
            <a href="{{ route('dashboard') }}">
                <x-application-logo class="block h-8 w-auto fill-current text-gray-800 dark:text-gray-200" />
            </a>
        </div>

        <x-dropdown align="right" width="48">
            <x-slot name="trigger">
                <button class="inline-flex items-center px-3 py-2 text-sm leading-4 font-medium rounded-md text-gray-500 dark:text-gray-400 bg-white dark:bg-gray-800 hover:text-gray-700 dark:hover:text-gray-300 focus:outline-none transition ease-in-out duration-150">
                    {{ Auth::user()->name }}
                    <svg class="fill-current h-4 w-4 ms-1" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">
                        <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                    </svg>
                </button>
            </x-slot>
            <x-slot name="content">
                <x-dropdown-link :href="route('profile.edit')">
                    Профиль
                </x-dropdown-link>
                {{-- Личный кабинет уведомлений (спека §15.4): личный раздел, не тенантный — рядом с профилем --}}
                <x-dropdown-link :href="route('notification-prefs.index')">
                    Уведомления
                </x-dropdown-link>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <x-dropdown-link :href="route('logout')"
                            onclick="event.preventDefault(); this.closest('form').submit();">
                        Выйти
                    </x-dropdown-link>
                </form>
            </x-slot>
        </x-dropdown>
    </div>
</div>

<!-- Desktop sidebar -->
<aside class="hidden lg:flex fixed inset-y-0 left-0 z-40 w-64 flex-col bg-white dark:bg-gray-800 border-e border-gray-100 dark:border-gray-700">
    <div class="h-16 flex items-center px-6 border-b border-gray-100 dark:border-gray-700">
        <a href="{{ route('dashboard') }}">
            <x-application-logo class="block h-9 w-auto fill-current text-gray-800 dark:text-gray-200" />
        </a>
    </div>

    <div class="flex-1 px-3 py-4 space-y-1 overflow-y-auto">
        @foreach ($navItems as $item)
            <a href="{{ $item['href'] }}"
               class="flex items-center gap-3 px-3 py-2 rounded-md text-sm font-medium transition ease-in-out duration-150
                      {{ $item['active']
                          ? 'bg-gray-100 dark:bg-gray-700 text-gray-800 dark:text-gray-200'
                          : 'text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700 hover:text-gray-800 dark:hover:text-gray-200' }}">
                <x-nav-icon :name="$item['key']" class="h-5 w-5 shrink-0" />
                {{ $item['label'] }}
            </a>
        @endforeach
    </div>

    <div class="px-3 py-4 border-t border-gray-100 dark:border-gray-700">
        <div class="px-3 pb-2 text-sm">
            <div class="font-medium text-gray-800 dark:text-gray-200">{{ Auth::user()->name }}</div>
            <div class="text-gray-500 dark:text-gray-400">{{ Auth::user()->email }}</div>
        </div>
        <a href="{{ route('profile.edit') }}"
           class="flex items-center gap-3 px-3 py-2 rounded-md text-sm font-medium text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700 hover:text-gray-800 dark:hover:text-gray-200 transition ease-in-out duration-150">
            <x-nav-icon name="settings" class="h-5 w-5 shrink-0" />
            Профиль
        </a>
        {{-- Личный кабинет уведомлений (спека §15.4): в блоке пользователя, не в тенантных пунктах сайдбара --}}
        <a href="{{ route('notification-prefs.index') }}"
           class="flex items-center gap-3 px-3 py-2 rounded-md text-sm font-medium transition ease-in-out duration-150
                  {{ request()->routeIs('notification-prefs.*')
                      ? 'bg-gray-100 dark:bg-gray-700 text-gray-800 dark:text-gray-200'
                      : 'text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700 hover:text-gray-800 dark:hover:text-gray-200' }}">
            <x-nav-icon name="notifications" class="h-5 w-5 shrink-0" />
            Уведомления
        </a>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <a href="{{ route('logout') }}"
               onclick="event.preventDefault(); this.closest('form').submit();"
               class="flex items-center gap-3 px-3 py-2 rounded-md text-sm font-medium text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700 hover:text-gray-800 dark:hover:text-gray-200 transition ease-in-out duration-150">
                <svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15m3 0l3-3m0 0l-3-3m3 3H9" />
                </svg>
                Выйти
            </a>
        </form>
    </div>
</aside>

<!-- Mobile bottom navigation -->
<nav class="lg:hidden fixed bottom-0 inset-x-0 z-30 bg-white dark:bg-gray-800 border-t border-gray-100 dark:border-gray-700 pb-[env(safe-area-inset-bottom)]">
    <div class="grid grid-cols-5">
        @foreach ($mobileItems as $item)
            <a href="{{ $item['href'] }}"
               class="flex flex-col items-center gap-0.5 py-2 text-[11px] font-medium transition ease-in-out duration-150
                      {{ $item['active']
                          ? 'text-indigo-600 dark:text-indigo-400'
                          : 'text-gray-500 dark:text-gray-400' }}">
                <x-nav-icon :name="$item['key']" class="h-6 w-6" />
                {{ $item['label'] }}
            </a>
        @endforeach
    </div>
</nav>
