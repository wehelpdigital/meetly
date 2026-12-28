{{-- The pages of a list (App\Support\LiveList): "11–20 of 57 meetings", then ‹ 1 … 4 5 6 … 12 ›. Plain links that
     work alone; inside a liveList (resources/js/app.js) each one loads its page in place. With one page it only
     tells a screen reader how many there are (data-list-status, read out after a search).
     $items: a LengthAwarePaginator; $noun: what one item is called ("meeting"); $label: the nav's name. --}}
@props(['items', 'noun' => 'item', 'label' => null])
@php
    use App\Support\LiveList;
    use Illuminate\Support\Str;
    $count = number_format($items->total()).' '.Str::plural($noun, $items->total());
    $link = 'inline-grid h-8 min-w-8 place-items-center rounded-lg px-2 text-xs font-bold transition';
@endphp
@if ($items->hasPages())
    <nav {{ $attributes->merge(['class' => 'flex flex-wrap items-center justify-between gap-x-4 gap-y-2']) }} aria-label="{{ $label ?? 'Pages of '.Str::plural($noun) }}" data-pager data-page-name="{{ $items->getPageName() }}">
        <p class="text-xs font-semibold text-ink-500" data-list-status>{{ number_format($items->firstItem()) }}–{{ number_format($items->lastItem()) }} of {{ $count }}</p>
        <div class="flex items-center gap-1">
            @if ($items->onFirstPage())
                <span class="{{ $link }} text-ink-300" aria-hidden="true"><x-lucide-chevron-left class="size-4" /></span>
            @else
                <a href="{{ $items->previousPageUrl() }}" class="{{ $link }} text-ink-700 hover:bg-ink-100 hover:text-ink-900" rel="prev" data-page-link aria-label="Previous page"><x-lucide-chevron-left class="size-4" /></a>
            @endif
            @foreach (LiveList::numbers($items) as $number)
                @if ($number === null)
                    <span class="{{ $link }} min-w-5 px-0 text-ink-400" aria-hidden="true">…</span>
                @elseif ($number === $items->currentPage())
                    <span class="{{ $link }} bg-lemon-100 text-ink-900 ring-1 ring-lemon-300" aria-current="page"><span class="sr-only">Page </span>{{ $number }}</span>
                @else
                    <a href="{{ $items->url($number) }}" class="{{ $link }} text-ink-700 hover:bg-ink-100 hover:text-ink-900" data-page-link><span class="sr-only">Page </span>{{ $number }}</a>
                @endif
            @endforeach
            @if ($items->hasMorePages())
                <a href="{{ $items->nextPageUrl() }}" class="{{ $link }} text-ink-700 hover:bg-ink-100 hover:text-ink-900" rel="next" data-page-link aria-label="Next page"><x-lucide-chevron-right class="size-4" /></a>
            @else
                <span class="{{ $link }} text-ink-300" aria-hidden="true"><x-lucide-chevron-right class="size-4" /></span>
            @endif
        </div>
    </nav>
@else
    <p class="sr-only" data-list-status data-page-name="{{ $items->getPageName() }}">{{ $count }}</p>
@endif
