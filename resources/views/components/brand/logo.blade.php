@props(['dark' => false, 'size' => 'size-9', 'text' => 'text-2xl'])
{{-- Mark + wordmark "LemonJuice.io", the words in SALTED LEMONS (font-logo, one weight: 400). text: the wordmark's
     size. dark: a light wordmark for dark backgrounds. --}}
<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2']) }}>
    <x-brand.mark :size="$size" />
    <span class="{{ $text }} font-logo font-normal tracking-[0.5px] whitespace-nowrap {{ $dark ? 'text-cream' : 'text-ink-950' }}">LemonJuice<span class="{{ $dark ? 'text-lemon-300' : 'text-brand-600' }}">.io</span></span>
</span>
