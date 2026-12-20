{{-- An address to copy into another site: $text, $done (the toast). --}}
<span class="mt-2 flex max-w-xl items-center gap-2">
    <code class="min-w-0 flex-1 rounded-xl bg-ink-50 px-3 py-2 font-mono text-xs break-all text-ink-900 ring-1 ring-ink-200">{{ $text }}</code>
    <button type="button" class="btn btn-light btn-sm shrink-0" x-on:click="Meetly.copy(@js($text), @js($done))"><x-lucide-copy class="size-4" /> Copy</button>
</span>
