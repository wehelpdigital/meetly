{{-- The pages of a list a page keeps in Alpine (recordings, decks, products): the same look as <x-ui.pager>, for a
     component that spreads ...Meetly.pages(12) into its data (resources/js/app.js) and shows pageSlice(list). Put it
     inside the list's [data-paged] box, whose top comes back into view when a page is turned.
     $list: the expression of the whole (searched, sorted) list, e.g. "shown()"; $noun: what one is called;
     $key: which of the component's lists, when it has two. --}}
@props(['list', 'noun' => 'item', 'label' => null, 'key' => 'list'])
@php
    use Illuminate\Support\Str;
    $link = 'inline-grid h-8 min-w-8 place-items-center rounded-lg px-2 text-xs font-bold transition';
    $nouns = Str::plural($noun);
    $k = \Illuminate\Support\Js::from($key);
@endphp
<nav {{ $attributes->merge(['class' => 'flex flex-wrap items-center justify-between gap-x-4 gap-y-2']) }} x-show="pageTotal({{ $list }}) > 1" x-cloak aria-label="{{ $label ?? 'Pages of '.$nouns }}" data-pager>
    <p class="text-xs font-semibold text-ink-500" x-text="pageRange({{ $list }}, @js($noun), @js($nouns), {{ $k }})"></p>
    <div class="flex items-center gap-1">
        <button type="button" class="{{ $link }} text-ink-700 hover:bg-ink-100 hover:text-ink-900 disabled:pointer-events-none disabled:text-ink-300" :disabled="pageAt({{ $list }}, {{ $k }}) <= 1" x-on:click="goPage(pageAt({{ $list }}, {{ $k }}) - 1, $el, {{ $k }})" aria-label="Previous page"><x-lucide-chevron-left class="size-4" /></button>
        <template x-for="(n, i) in pageNumbers({{ $list }}, {{ $k }})" :key="i + ':' + n">
            <span class="contents">
                <span x-show="n === null" class="{{ $link }} min-w-5 px-0 text-ink-400" aria-hidden="true">…</span>
                <button type="button" x-show="n !== null" class="{{ $link }}" :class="n === pageAt({{ $list }}, {{ $k }}) ? 'bg-lemon-100 text-ink-900 ring-1 ring-lemon-300' : 'text-ink-700 hover:bg-ink-100 hover:text-ink-900'"
                    :aria-current="n === pageAt({{ $list }}, {{ $k }}) ? 'page' : null" x-on:click="goPage(n, $el, {{ $k }})"><span class="sr-only">Page </span><span x-text="n"></span></button>
            </span>
        </template>
        <button type="button" class="{{ $link }} text-ink-700 hover:bg-ink-100 hover:text-ink-900 disabled:pointer-events-none disabled:text-ink-300" :disabled="pageAt({{ $list }}, {{ $k }}) >= pageTotal({{ $list }})" x-on:click="goPage(pageAt({{ $list }}, {{ $k }}) + 1, $el, {{ $k }})" aria-label="Next page"><x-lucide-chevron-right class="size-4" /></button>
    </div>
</nav>
