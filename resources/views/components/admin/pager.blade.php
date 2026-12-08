@props(['page' => 1, 'pages' => 1, 'total' => null])
{{-- Pages for lists that come from DS AXIS (keeps the other filters in the URL). --}}
@if ($pages > 1)
    <nav class="flex items-center justify-between gap-3 border-t border-ink-100 px-4 py-3 text-sm sm:px-6" aria-label="Pages">
        <p class="text-ink-500">Page {{ $page }} of {{ $pages }}@if ($total !== null) · {{ number_format($total) }} in all @endif</p>
        <div class="flex gap-2">
            @if ($page > 1)
                <a href="{{ request()->fullUrlWithQuery(['page' => $page - 1]) }}" class="btn btn-light btn-sm"><x-lucide-chevron-left class="size-4" /> Newer</a>
            @endif
            @if ($page < $pages)
                <a href="{{ request()->fullUrlWithQuery(['page' => $page + 1]) }}" class="btn btn-light btn-sm">Older <x-lucide-chevron-right class="size-4" /></a>
            @endif
        </div>
    </nav>
@endif
