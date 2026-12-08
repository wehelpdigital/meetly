@props(['label', 'value', 'hint' => null, 'icon' => 'activity', 'tone' => 'brand', 'href' => null])
@php
    $tones = [
        'brand' => 'bg-brand-50 text-brand-600 ring-brand-100',
        'accent' => 'bg-accent-50 text-accent-600 ring-accent-100',
        'green' => 'bg-emerald-50 text-emerald-600 ring-emerald-100',
        'amber' => 'bg-amber-50 text-amber-700 ring-amber-200',
        'ink' => 'bg-ink-100 text-ink-700 ring-ink-200',
    ];
    $tag = $href ? 'a' : 'div';
@endphp
<{{ $tag }} @if ($href) href="{{ $href }}" @endif {{ $attributes->merge(['class' => 'card flex items-start gap-4 p-5' . ($href ? ' transition hover:-translate-y-0.5 hover:shadow-lift' : '')]) }}>
    <span class="grid size-11 shrink-0 place-items-center rounded-2xl ring-1 {{ $tones[$tone] ?? $tones['brand'] }}">
        <x-dynamic-component :component="'lucide-' . $icon" class="size-5" />
    </span>
    <span class="min-w-0">
        <span class="block text-xs font-bold tracking-wide text-ink-500 uppercase">{{ $label }}</span>
        <span class="mt-1 block truncate text-2xl font-extrabold tracking-tight text-ink-900">{{ $value }}</span>
        @if ($hint)<span class="mt-0.5 block text-xs text-ink-500">{{ $hint }}</span>@endif
    </span>
</{{ $tag }}>
