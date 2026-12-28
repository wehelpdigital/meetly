{{-- A recording card's Put online and Make smaller (the Recordings page's grid): shown while its file is found on this
     computer. Over the card's link (z-10), so they can be pressed. The page's x-data is recordingLibrary() with onlineVideos(). --}}
<div x-show="canPut(r) || onlineFor(r) || canShrink(r)" x-cloak class="relative z-10 flex flex-wrap gap-2 border-t border-ink-100 px-3 py-2">
    <button type="button" x-show="canPut(r)" class="btn btn-light btn-sm grow" x-on:click="putOnline(r)" :disabled="sending[r.id] !== undefined" data-put-online>
        <x-lucide-globe class="size-3.5" /> <span x-text="sending[r.id] !== undefined ? 'Uploading… ' + Math.round(sending[r.id] * 100) + '%' : 'Put online'"></span>
    </button>
    <a x-show="canShrink(r)" :href="r.convert" class="btn btn-light btn-sm grow" title="Make a smaller copy, or save it in another format (the video converter)" data-make-smaller>
        <x-lucide-shrink class="size-3.5" /> Make smaller
    </a>
    <button type="button" x-show="onlineFor(r)" class="flex grow items-center justify-center gap-1.5 text-xs font-semibold text-emerald-700 hover:underline" x-on:click="copyLink(onlineFor(r))">
        <x-lucide-globe class="size-3.5" /> Online · Copy link
    </button>
</div>
