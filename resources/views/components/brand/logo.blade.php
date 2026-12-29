@props(['dark' => false, 'size' => 'size-9', 'text' => 'text-2xl'])
{{-- Mark + wordmark "LemonJuice.io", the words in LEMON MILK (font-logo), which writes them in capitals. text: the
     wordmark's size; the capitals are drawn at 0.85 of it so they sit level with the mark. dark: a light wordmark for
     dark backgrounds. ".io" is zest (brand-600, a shade deeper than the mark's rind so it reads at this size), lemon on dark. uppercase keeps the stand-in font in capitals too while LEMON MILK loads. The letters sit 0.5px apart. --}}
<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2']) }}>
    <x-brand.mark :size="$size" />
    <span class="{{ $text }}"><span class="font-logo text-[0.85em] font-bold tracking-[0.5px] whitespace-nowrap uppercase {{ $dark ? 'text-cream' : 'text-ink-950' }}">LemonJuice<span class="{{ $dark ? 'text-lemon-300' : 'text-brand-600' }}">.io</span></span></span>
</span>
