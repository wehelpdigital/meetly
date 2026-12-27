@props(['dark' => false, 'size' => 'size-9', 'text' => 'text-2xl'])
{{-- Mark + wordmark "LemonJuice.io". dark: a light wordmark for dark backgrounds. --}}
<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2']) }}>
    <x-brand.mark :size="$size" />
    <span class="{{ $text }} font-extrabold tracking-[-0.035em] whitespace-nowrap {{ $dark ? 'text-cream' : 'text-ink-950' }}">LemonJuice<span class="{{ $dark ? 'text-lemon-300' : 'text-brand-600' }}">.io</span></span>
</span>
