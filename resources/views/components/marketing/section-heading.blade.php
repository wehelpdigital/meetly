@props(['eyebrow' => null, 'title', 'lead' => null, 'align' => 'center', 'dark' => false, 'id' => null])
{{-- A section's eyebrow + h2 + lead paragraph. --}}
<div {{ $attributes->merge(['class' => ($align === 'center' ? 'mx-auto max-w-3xl text-center' : 'max-w-2xl')]) }}>
    @if ($eyebrow)
        <p class="{{ $dark ? 'inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-bold tracking-wide text-brand-200 uppercase ring-1 ring-white/15' : 'eyebrow' }}">{{ $eyebrow }}</p>
    @endif
    <h2 @if ($id) id="{{ $id }}" @endif class="mt-4 text-3xl leading-tight font-extrabold tracking-tight text-balance sm:text-4xl lg:text-[2.75rem] {{ $dark ? 'text-white' : 'text-ink-900' }}">{!! $title !!}</h2>
    @if ($lead)
        <p class="mt-4 text-base leading-7 text-pretty sm:text-lg sm:leading-8 {{ $dark ? 'text-ink-300' : 'text-ink-600' }}">{!! $lead !!}</p>
    @endif
    {{ $slot }}
</div>
