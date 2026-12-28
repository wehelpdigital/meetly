{{-- The Recordings page's Online tab: the videos put online (OnlineVideoController), each with Play, Copy link, Embed
     and Delete, and the storage they use. Play and Embed open in a layer over the page (Play's is in index.blade.php:
     recordings on this computer play in it too). The page's x-data is recordingLibrary() with onlineVideos(). --}}
<div x-show="tab === 'online'" x-cloak class="scroll-mt-24 space-y-4" data-online-list data-paged>
    <p class="text-sm text-ink-600">
        Anyone with a video’s link can watch it, with no sign-in, and you can show it on your own website. Online videos count toward your storage:
        <strong class="text-ink-900" x-text="bytes(put.used)"></strong> of <span x-text="bytes(put.cap)"></span> used.
        <a :href="put.storageUrl" class="font-semibold text-brand-700 hover:underline">Add storage</a>
    </p>

    <template x-if="!online.length">
        <div class="card flex flex-col items-center px-6 py-12 text-center">
            <span class="grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600"><x-lucide-globe class="size-7" /></span>
            <h2 class="mt-4 text-lg font-extrabold text-ink-900">No videos online yet</h2>
            <p class="mt-1 max-w-md text-sm text-ink-600">Press <strong>Put online</strong> on a recording that’s on this computer, or <strong>Also put it online</strong> after you save a video in the video editor.</p>
        </div>
    </template>

    {{-- past 6 videos a search by name; 12 a page --}}
    <div x-show="online.length > 6" x-cloak class="relative max-w-md">
        <x-lucide-search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-ink-400" />
        <input type="search" x-model.debounce.150ms="qOnline" class="field pl-10" placeholder="Search videos online by name" aria-label="Search videos online" autocomplete="off" data-online-search>
    </div>
    <div x-show="online.length && !onlineShown().length" x-cloak class="card px-6 py-8 text-center">
        <p class="font-semibold text-ink-900">No video online matches “<span x-text="qOnline"></span>”.</p>
        <button type="button" class="btn btn-ghost btn-sm mt-3" x-on:click="qOnline = ''">Clear the search</button>
    </div>

    <div x-show="onlineShown().length" class="card divide-y divide-ink-100 overflow-hidden">
        <template x-for="v in pageSlice(onlineShown(), 'online')" :key="v.id">
            <div class="flex flex-col gap-3 p-3 sm:flex-row sm:items-center sm:p-4" data-online-video>
                <button type="button" class="group relative grid aspect-video w-full shrink-0 place-items-center overflow-hidden rounded-lg bg-gradient-to-br from-ink-800 to-brand-950 text-white sm:w-40" x-on:click="play(v)" :aria-label="'Play ' + v.name">
                    <template x-if="v.thumb"><img :src="v.thumb" alt="" class="absolute inset-0 size-full object-cover" loading="lazy"></template>
                    <span class="relative grid size-10 place-items-center rounded-full bg-ink-950/60 transition group-hover:scale-[1.03]"><x-lucide-play class="size-5" /></span>
                    <span x-show="v.duration" class="absolute right-1.5 bottom-1.5 rounded bg-ink-950/75 px-1 text-[11px] font-semibold tabular-nums" x-text="clock(v.duration)"></span>
                </button>
                <div class="min-w-0 flex-1">
                    <p class="truncate font-bold text-ink-900" x-text="v.name"></p>
                    <p class="truncate text-sm text-ink-500"><span x-text="v.sizeLabel"></span> · Online since <span x-text="v.date"></span></p>
                    <a :href="v.watchUrl" target="_blank" rel="noopener" class="mt-0.5 block truncate text-xs font-medium text-brand-700 hover:underline" x-text="v.watchUrl"></a>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="btn btn-light btn-sm" x-on:click="copyLink(v)"><x-lucide-link class="size-4" /> Copy link</button>
                    <button type="button" class="btn btn-light btn-sm" x-on:click="openEmbed(v)" data-embed><x-lucide-code class="size-4" /> Embed</button>
                    <button type="button" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700" x-on:click="removeOnline(v)" :disabled="removing === v.id"><x-lucide-trash-2 class="size-4" /> Delete</button>
                </div>
            </div>
        </template>
    </div>
    <x-ui.pager-local list="onlineShown()" key="online" noun="video" />

    {{-- Embed --}}
    <template x-if="embedding">
        <div class="fixed inset-0 z-50 m-0 flex items-end justify-center p-0 sm:items-center sm:p-6" role="dialog" aria-modal="true" aria-label="Embed" x-on:keydown.escape.window="embedding = null">
            <div class="absolute inset-0 bg-ink-950/60 backdrop-blur-sm" x-on:click="embedding = null"></div>
            <div class="relative max-h-[92vh] w-full max-w-lg overflow-y-auto rounded-t-3xl bg-white p-6 shadow-lift sm:rounded-3xl">
                <div class="mb-4 flex items-start justify-between gap-4">
                    <h2 class="text-lg font-bold text-ink-900">Put it on your website</h2>
                    <button type="button" class="-m-1.5 rounded-lg p-1.5 text-ink-500 hover:bg-ink-100 hover:text-ink-900" x-on:click="embedding = null" aria-label="Close"><x-lucide-x class="size-5" /></button>
                </div>
                <p class="text-sm text-ink-600">Paste this code where the video should show. It plays from LemonJuice, with no sign-in.</p>
                <div class="mt-4 space-y-2">
                    <label class="flex items-start gap-3">
                        <input type="radio" value="responsive" class="mt-0.5" x-model="embedSize">
                        <span class="text-sm"><span class="font-semibold text-ink-900">Fits the page</span><span class="block text-ink-600">As wide as the space it’s in, on phones too.</span></span>
                    </label>
                    <label class="flex items-start gap-3">
                        <input type="radio" value="fixed" class="mt-0.5" x-model="embedSize">
                        <span class="text-sm"><span class="font-semibold text-ink-900">A set size</span></span>
                    </label>
                    <div x-show="embedSize === 'fixed'" class="flex items-center gap-2 pl-7">
                        <label class="sr-only" for="embedW">Width</label>
                        <input id="embedW" type="number" min="160" max="3840" class="field w-24" x-model.number="embedW">
                        <span class="text-ink-500">×</span>
                        <label class="sr-only" for="embedH">Height</label>
                        <input id="embedH" type="number" min="90" max="2160" class="field w-24" x-model.number="embedH">
                        <span class="text-sm text-ink-500">pixels</span>
                    </div>
                </div>
                <label for="embedCode" class="field-label mt-4">Code</label>
                <textarea id="embedCode" rows="4" class="field font-mono text-xs" readonly x-text="embedCode()" x-on:focus="$el.select()"></textarea>
                <div class="mt-4 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <a :href="embedding.embedUrl" target="_blank" rel="noopener" class="btn btn-ghost">See the player</a>
                    <button type="button" class="btn btn-primary" x-on:click="copyEmbed()"><x-lucide-copy class="size-4" /> Copy the code</button>
                </div>
            </div>
        </div>
    </template>
</div>
