{{-- The sun/moon button: the other look of the one showing (Meetly.theme). The icon follows the page's own class, so it is right before script runs. --}}
<button type="button" x-data="themePicker" x-on:click="flip()" x-bind:aria-label="dark ? 'Use the light look' : 'Use the dark look'" aria-label="Light or dark look" title="Light or dark look"
    {{ $attributes->class('grid size-10 place-items-center rounded-full text-ink-700 hover:bg-ink-50 hover:text-ink-950') }}>
    <x-lucide-moon class="size-5 dark:hidden" />
    <x-lucide-sun class="hidden size-5 dark:block" />
</button>
