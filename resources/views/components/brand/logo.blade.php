@props(['dark' => false, 'size' => 'size-9', 'text' => 'text-2xl'])
{{-- Mark + wordmark. dark: white wordmark for dark backgrounds. --}}
<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2.5']) }}>
    <x-brand.mark :size="$size" />
    <span class="{{ $text }} font-extrabold tracking-[-0.04em] {{ $dark ? 'text-white' : 'text-ink-900' }}">meetly</span>
</span>
