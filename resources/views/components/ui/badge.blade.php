@props(['color' => 'brand'])
@php
    $colors = [
        'brand' => 'bg-lemon-100 text-ink-800 ring-1 ring-lemon-300',
        'accent' => 'bg-accent-50 text-accent-700 ring-1 ring-accent-100',
        'green' => 'bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100',
        'amber' => 'bg-amber-50 text-amber-800 ring-1 ring-amber-200',
        'red' => 'bg-red-50 text-red-700 ring-1 ring-red-100',
        'gray' => 'bg-ink-100 text-ink-700 ring-1 ring-ink-200',
        'dark' => 'bg-ink-900 text-white dark:ring-1 dark:ring-white/20',
    ];
@endphp
<span {{ $attributes->merge(['class' => 'badge ' . ($colors[$color] ?? $colors['brand'])]) }}>{{ $slot }}</span>
