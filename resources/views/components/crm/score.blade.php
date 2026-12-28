@props(['stats', 'size' => 'sm'])
{{-- A contact's engagement score as a badge: the number and its band, coloured by band (App\Services\Crm\Engagement). --}}
@php
    [$label, , $colour] = \App\Services\Crm\Engagement::BANDS[$stats['band']] ?? \App\Services\Crm\Engagement::BANDS['quiet'];
@endphp
<x-ui.badge :color="$colour" {{ $attributes->merge(['class' => 'tabular-nums whitespace-nowrap' . ($size === 'lg' ? ' text-sm px-3 py-1' : ''), 'title' => 'Engagement score ' . $stats['score'] . ' of 100: ' . mb_strtolower($label)]) }} data-score="{{ $stats['score'] }}">
    <span class="font-extrabold">{{ $stats['score'] }}</span> · {{ $label }}
</x-ui.badge>
