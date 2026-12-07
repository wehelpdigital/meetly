@props(['variant' => 'primary', 'size' => null, 'href' => null, 'type' => 'button', 'icon' => null, 'iconRight' => null])
@php
    $classes = trim('btn btn-' . $variant . ($size ? ' btn-' . $size : ''));
    $iconClass = $size === 'lg' ? 'size-5' : ($size === 'sm' ? 'size-3.5' : 'size-4');
@endphp
@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $classes]) }}>
        @if ($icon)<x-dynamic-component :component="'lucide-' . $icon" :class="$iconClass" />@endif
        {{ $slot }}
        @if ($iconRight)<x-dynamic-component :component="'lucide-' . $iconRight" :class="$iconClass" />@endif
    </a>
@else
    <button type="{{ $type }}" {{ $attributes->merge(['class' => $classes]) }}>
        @if ($icon)<x-dynamic-component :component="'lucide-' . $icon" :class="$iconClass" />@endif
        {{ $slot }}
        @if ($iconRight)<x-dynamic-component :component="'lucide-' . $iconRight" :class="$iconClass" />@endif
    </button>
@endif
