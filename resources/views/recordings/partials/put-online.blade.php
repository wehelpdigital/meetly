{{-- A recording card's Put online (the Recordings page's grid): shown while its file is found on this computer. Over
     the card's link (z-10), so it can be pressed. The page's x-data is recordingLibrary() with onlineVideos(). --}}
<div x-show="canPut(r) || onlineFor(r)" x-cloak class="relative z-10 border-t border-ink-100 px-3 py-2">
    <button type="button" x-show="canPut(r)" class="btn btn-light btn-sm w-full" x-on:click="putOnline(r)" :disabled="sending[r.id] !== undefined" data-put-online>
        <x-lucide-globe class="size-3.5" /> <span x-text="sending[r.id] !== undefined ? 'Uploading… ' + Math.round(sending[r.id] * 100) + '%' : 'Put online'"></span>
    </button>
    <button type="button" x-show="onlineFor(r)" class="flex w-full items-center justify-center gap-1.5 text-xs font-semibold text-emerald-700 hover:underline" x-on:click="copyLink(onlineFor(r))">
        <x-lucide-globe class="size-3.5" /> Online · Copy link
    </button>
</div>
