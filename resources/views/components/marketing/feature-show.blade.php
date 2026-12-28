@props([
    'id',
    'icon',
    'eyebrow',
    'title',
    'lead' => null,
    'points' => [],
    'video' => null,
    'videoLabel' => null,
    'plan' => null,
    'reverse' => false,
    'dark' => false,
])
{{--
    One feature on the Features page: what it does on one side and a short screen video of it on the other
    (x-marketing.feature-video). The "fallback" slot shows when there is no video file. points are lines
    written in the page itself (they may hold <strong>); plan is a small badge such as "Every plan".
    With neither a video file nor a fallback, the text takes the whole width.
--}}
@php
    $hasVisual = ($video && is_file(public_path('videos/features/' . $video . '.mp4'))) || isset($fallback);
@endphp
<div id="{{ $id }}" {{ $attributes->merge(['class' => 'grid scroll-mt-28 grid-cols-1 items-center gap-10 lg:gap-16 ' . ($hasVisual ? 'lg:grid-cols-2' : '')]) }}>
    <div @class(['lg:order-2' => $reverse && $hasVisual, 'mx-auto max-w-4xl' => ! $hasVisual])>
        <div class="flex flex-wrap items-center gap-2">
            <p class="{{ $dark ? 'inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-bold tracking-wide text-lemon-200 uppercase ring-1 ring-white/15' : 'eyebrow' }}">
                <x-dynamic-component :component="'lucide-' . $icon" class="size-3.5" /> {{ $eyebrow }}
            </p>
            @if ($plan)
                <span class="rounded-full px-2.5 py-1 text-[11px] font-bold {{ $dark ? 'bg-white/10 text-ink-200' : 'bg-white text-ink-600 ring-1 ring-ink-200' }}">{{ $plan }}</span>
            @endif
        </div>
        <h2 id="{{ $id }}-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance sm:text-4xl {{ $dark ? 'text-white' : 'text-ink-900' }}">{{ $title }}</h2>
        @if ($lead)
            <p class="mt-4 text-lg leading-8 text-pretty {{ $dark ? 'text-ink-300' : 'text-ink-600' }}">{{ $lead }}</p>
        @endif
        @if ($points)
            <ul class="mt-6 grid grid-cols-1 gap-3 {{ $hasVisual ? '' : 'sm:grid-cols-2 sm:gap-x-8' }} {{ $dark ? 'text-ink-200' : 'text-ink-700' }}">
                @foreach ($points as $point)
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 {{ $dark ? 'text-lemon-300' : 'text-emerald-600' }}" /> <span>{!! $point !!}</span></li>
                @endforeach
            </ul>
        @endif
        {{ $slot }}
    </div>
    @if ($hasVisual)
        <div @class(['lg:order-1' => $reverse])>
            @if ($video)
                <x-marketing.feature-video :name="$video" :label="$videoLabel ?? $eyebrow">{{ $fallback ?? '' }}</x-marketing.feature-video>
            @else
                {{ $fallback }}
            @endif
        </div>
    @endif
</div>
