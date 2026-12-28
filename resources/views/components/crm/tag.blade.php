@props(['tag', 'size' => 'sm'])
{{-- A contact tag as a coloured badge. $tag: a CrmTag, or {name, color} (the colour names are CrmTag::COLORS). --}}
@php
    $classes = [
        'lemon' => 'bg-lemon-100 text-lemon-900 ring-lemon-300',
        'leaf' => 'bg-brand-50 text-brand-800 ring-brand-200',
        'sky' => 'bg-sky-50 text-sky-800 ring-sky-200',
        'violet' => 'bg-violet-50 text-violet-800 ring-violet-200',
        'rose' => 'bg-rose-50 text-rose-800 ring-rose-200',
        'orange' => 'bg-orange-50 text-orange-800 ring-orange-200',
        'teal' => 'bg-teal-50 text-teal-800 ring-teal-200',
        'ink' => 'bg-ink-100 text-ink-800 ring-ink-200',
    ];
    $color = is_array($tag) ? ($tag['color'] ?? 'lemon') : $tag->color;
    $name = is_array($tag) ? ($tag['name'] ?? '') : $tag->name;
@endphp
<span {{ $attributes->class(['inline-flex max-w-full items-center gap-1 rounded-full font-semibold ring-1 ring-inset', $size === 'xs' ? 'px-2 py-0 text-[11px]' : 'px-2.5 py-0.5 text-xs', $classes[$color] ?? $classes['lemon']]) }}>
    <x-lucide-tag class="size-3 shrink-0 opacity-70" /><span class="truncate">{{ $name }}</span>{{ $slot }}
</span>
