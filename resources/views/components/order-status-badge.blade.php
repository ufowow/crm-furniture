@php
    // $status — представление статуса из JSON заказа (key, name, color).
    // Цвет берётся из статуса мастерской (спека §4.3); к 6-значному hex добавляется
    // альфа-канал, чтобы фон бейджа был полупрозрачным.
    $color = $status['color'] ?? '#9ca3af';
@endphp

<span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium whitespace-nowrap"
      style="background-color: {{ $color }}1a; color: {{ $color }};">
    {{ $status['name'] }}
</span>
