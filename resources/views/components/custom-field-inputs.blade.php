@props([
    // Активные определения сущности (спека §4.4).
    'defs',
    // Сохранённые значения custom_fields модели (при создании — пусто).
    'values' => [],
])

@php
    // Значение поля: старый ввод при ошибке валидации, иначе сохранённое.
    $fieldValue = fn ($def) => old('custom_fields.'.$def->key, $values[$def->key] ?? null);
@endphp

<div class="space-y-4">
    @foreach ($defs as $def)
        @php($id = 'custom-field-'.$def->key)
        <div>
            @if ($def->type === \App\Models\CustomFieldDef::TYPE_BOOL)
                <x-input-label :for="$id" :value="$def->label.($def->required ? ' *' : '')" />
                {{-- Скрытый ноль перед чекбоксом: без галочки уйдёт 0, с галочкой — 1 --}}
                <input type="hidden" name="custom_fields[{{ $def->key }}]" value="0">
                <label class="mt-1 flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                    <input id="{{ $id }}" type="checkbox" name="custom_fields[{{ $def->key }}]" value="1"
                           @checked((bool) $fieldValue($def))
                           class="rounded border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-indigo-600 focus:ring-indigo-500" />
                    {{ \App\Models\CustomFieldDef::TYPE_LABELS[$def->type] }}
                </label>
            @else
                <x-input-label :for="$id" :value="$def->label.($def->required ? ' *' : '')" />
                @if ($def->type === \App\Models\CustomFieldDef::TYPE_SELECT)
                    <select id="{{ $id }}" name="custom_fields[{{ $def->key }}]" @required($def->required)
                            class="block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm">
                        <option value="">{{ __('Выберите') }}</option>
                        @foreach ($def->options ?? [] as $option)
                            <option value="{{ $option }}" @selected((string) $fieldValue($def) === $option)>{{ $option }}</option>
                        @endforeach
                    </select>
                @elseif ($def->type === \App\Models\CustomFieldDef::TYPE_NUMBER)
                    <x-text-input :id="$id" name="custom_fields[{{ $def->key }}]" type="number" step="any"
                                  @required($def->required) class="block mt-1 w-full" :value="$fieldValue($def)" />
                @elseif ($def->type === \App\Models\CustomFieldDef::TYPE_DATE)
                    <x-text-input :id="$id" name="custom_fields[{{ $def->key }}]" type="date"
                                  @required($def->required) class="block mt-1 w-full" :value="$fieldValue($def)" />
                @else
                    <x-text-input :id="$id" name="custom_fields[{{ $def->key }}]"
                                  @required($def->required) class="block mt-1 w-full" :value="$fieldValue($def)" />
                @endif
            @endif

            <x-input-error :messages="$errors->get('custom_fields.'.$def->key)" class="mt-2" />
        </div>
    @endforeach
</div>
