<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Задания') }}
        </h2>
    </x-slot>

    @php
        $taskStatuses = ['todo' => 'Ожидает', 'in_progress' => 'В работе', 'done' => 'Готово'];
        $statusLabels = ['todo' => 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300',
            'in_progress' => 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900 dark:text-indigo-200',
            'done' => 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200'];
    @endphp

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <div class="p-4 bg-green-100 dark:bg-green-900 text-green-800 dark:text-green-200 rounded-lg">
                    {{ session('success') }}
                </div>
            @endif

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="flex items-center justify-between gap-3">
                    <h3 class="font-semibold text-lg text-gray-900 dark:text-gray-100">{{ __('Задания мастерской') }}</h3>

                    <a href="{{ route('orders.index') }}"
                       class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300 underline">
                        {{ __('К списку заказов') }}
                    </a>
                </div>

                @if (empty($tasks))
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('Заданий пока нет') }}</p>
                @else
                    <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($tasks as $task)
                            <li class="flex flex-col gap-3 py-4 lg:flex-row lg:items-center lg:justify-between">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-medium text-gray-900 dark:text-gray-100">{{ $task['title'] }}</span>

                                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $statusLabels[$task['status']] ?? $statusLabels['todo'] }}">
                                            {{ $taskStatuses[$task['status']] ?? $task['status'] }}
                                        </span>
                                    </div>

                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        @if ($task['order_number'])
                                            <a href="{{ route('orders.show', $task['order_id']) }}"
                                               class="text-indigo-600 dark:text-indigo-400 hover:underline">
                                                {{ __('Заказ :number', ['number' => $task['order_number']]) }}
                                            </a>
                                            <span class="mx-1">·</span>
                                        @endif

                                        {{ $task['assignee_name'] ?: __('свободно') }}
                                    </div>
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    @if ($scopeTake !== null && $task['status'] === 'todo'
                                        && ($task['assignee_id'] === null || $task['assignee_id'] === $userId || $scopeTake === 'all'))
                                        <form method="POST" action="{{ route('tasks.take', $task['id']) }}">
                                            @csrf
                                            <x-secondary-button>{{ __('Взять') }}</x-secondary-button>
                                        </form>
                                    @endif

                                    @if ($scopeComplete !== null && $task['status'] === 'in_progress'
                                        && ($task['assignee_id'] === $userId || $scopeComplete === 'all'))
                                        <form method="POST" action="{{ route('tasks.complete', $task['id']) }}">
                                            @csrf
                                            <x-primary-button>{{ __('Завершить') }}</x-primary-button>
                                        </form>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
