{{--
    The Decks page (DecksController@index): a card for each presentation deck,
    with a picture of its first slide, and a new deck in a chosen size. The
    pictures are drawn in the browser by public/deck-app/js/deck-render.js, the
    same drawing the deck editor, the meeting room and the video editor use;
    deck-library.js gives the ready-made looks a new deck can start with.
--}}
@php
    $v = fn (string $path) => \App\Services\Media\MediaStorage::versioned($path);
@endphp
<x-layouts.app title="Decks" heading="Decks" subheading="Make slides in LemonJuice and show them in your meetings, webinars, live videos and edited videos.">
    <div x-data="decksPage(@js(['decks' => $decks, 'sizes' => $sizes, 'max' => $max, 'urls' => ['store' => route('decks.store'), 'one' => url('/decks')]]))" class="space-y-6">
        <x-ui.card>
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="min-w-0 flex-1">
                    <h2 class="text-lg font-bold text-ink-900">Start a new deck</h2>
                    <p class="mt-1 text-sm text-ink-600">Pick its shape. Wide for meetings and screens, tall for phones, Reels and TikTok.</p>
                </div>
                <button type="button" class="btn btn-primary" x-on:click="start('desktop')" :disabled="items.length >= max" data-new-deck><x-lucide-plus class="size-4" /> New deck</button>
            </div>
            <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                <template x-for="(s, key) in sizes" :key="key">
                    <button type="button" class="group flex flex-col items-center gap-2 rounded-2xl border border-ink-100 bg-ink-50/60 p-3 text-center transition hover:border-brand-300 hover:bg-brand-50" x-on:click="start(key)" :disabled="items.length >= max" :data-size="key">
                        <span class="grid h-14 w-full place-items-center">
                            <span class="block rounded-md border-2 border-ink-300 bg-white shadow-sm transition group-hover:border-brand-500" :style="shapeStyle(s.width, s.height, 52)"></span>
                        </span>
                        <span class="text-sm font-bold text-ink-900" x-text="s.label"></span>
                        <span class="text-[11px] leading-tight text-ink-500" x-text="s.width + ' × ' + s.height"></span>
                    </button>
                </template>
                <button type="button" class="group flex flex-col items-center gap-2 rounded-2xl border border-dashed border-ink-200 p-3 text-center transition hover:border-brand-300 hover:bg-brand-50" x-on:click="start('custom')" :disabled="items.length >= max">
                    <span class="grid h-14 w-full place-items-center"><x-lucide-ruler class="size-7 text-ink-400 group-hover:text-brand-600" /></span>
                    <span class="text-sm font-bold text-ink-900">Your own size</span>
                    <span class="text-[11px] leading-tight text-ink-500">Any width and height</span>
                </button>
            </div>
            <p class="mt-3 text-xs text-ink-500" x-show="items.length >= max" x-text="'You have ' + max + ' decks, the most you can keep. Delete one to make another.'"></p>
        </x-ui.card>

        <template x-if="items.length === 0">
            <x-ui.card class="text-center">
                <x-lucide-gallery-horizontal-end class="mx-auto size-10 text-ink-300" aria-hidden="true" />
                <p class="mt-3 text-sm text-ink-600">No decks yet. Make your first one: start from a ready-made look and change the words.</p>
            </x-ui.card>
        </template>

        <div x-show="items.length" class="flex scroll-mt-24 flex-wrap items-center gap-3" data-paged>
            <h2 class="text-base font-bold text-ink-900">Your decks <span class="font-semibold text-ink-500" x-text="'(' + items.length + ')'"></span></h2>
            <span class="flex-1"></span>
            <label class="relative">
                <span class="sr-only">Find a deck</span>
                <x-lucide-search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-ink-400" />
                <input type="search" class="field h-10 w-56 pl-9" placeholder="Find a deck" x-model="find">
            </label>
        </div>

        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4" x-show="items.length">
            <template x-for="d in pageSlice(shown())" :key="d.id">
                <article class="group flex flex-col overflow-hidden rounded-3xl bg-white shadow-soft ring-1 ring-ink-100 transition hover:-translate-y-0.5 hover:shadow-lift" data-deck>
                    <a :href="d.editUrl" class="relative block bg-ink-900/90" :aria-label="'Open ' + d.name">
                        <div class="aspect-video overflow-hidden bg-[radial-gradient(circle_at_30%_20%,#2a2d55,#12142a)] p-3">
                            <div class="grid size-full place-items-center [container-type:size]">
                                <canvas class="block rounded-lg shadow-lg ring-1 ring-white/10" :style="fitStyle(d.width, d.height)" x-effect="draw($el, d)" data-thumb></canvas>
                            </div>
                        </div>
                        <span class="absolute left-3 top-3 inline-flex items-center gap-1 rounded-full bg-black/55 px-2.5 py-1 text-[11px] font-bold text-white backdrop-blur">
                            <template x-if="d.height > d.width"><x-lucide-smartphone class="size-3" /></template>
                            <template x-if="d.height <= d.width"><x-lucide-monitor class="size-3" /></template>
                            <span x-text="d.size"></span>
                        </span>
                        <span class="absolute bottom-3 right-3 rounded-full bg-black/55 px-2.5 py-1 text-[11px] font-bold text-white backdrop-blur" x-text="d.slides + (d.slides === 1 ? ' slide' : ' slides')"></span>
                    </a>
                    <div class="flex min-w-0 flex-1 flex-col gap-1 px-5 pt-4">
                        <h3 class="truncate text-base font-bold text-ink-900" x-text="d.name" :title="d.name"></h3>
                        <p class="text-xs text-ink-500" x-text="'Changed ' + d.updatedHuman"></p>
                    </div>
                    <div class="mt-3 flex items-center gap-1 border-t border-ink-100 px-3 py-2.5">
                        <a :href="d.editUrl" class="btn btn-primary btn-sm"><x-lucide-pencil class="size-3.5" /> Open</a>
                        <a :href="d.editUrl + '?present=1'" class="btn btn-ghost btn-sm" title="Show it full screen"><x-lucide-play class="size-3.5" /> Present</a>
                        <span class="flex-1"></span>
                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="rename(d)" :aria-label="'Rename ' + d.name" title="Rename"><x-lucide-pencil-line class="size-3.5" /></button>
                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="duplicate(d)" :disabled="items.length >= max" :aria-label="'Copy ' + d.name" title="Make a copy"><x-lucide-copy class="size-3.5" /></button>
                        <button type="button" class="btn btn-ghost btn-sm text-red-600" x-on:click="remove(d)" :aria-label="'Delete ' + d.name" title="Delete"><x-lucide-trash-2 class="size-3.5" /></button>
                    </div>
                </article>
            </template>
        </div>
        <p class="text-center text-sm text-ink-500" x-show="items.length && !shown().length">No deck has that name.</p>
        <x-ui.pager-local list="shown()" noun="deck" />

        <x-ui.card class="bg-gradient-to-br from-brand-50 to-white">
            <h2 class="text-base font-bold text-ink-900">Where your decks show</h2>
            <ul class="mt-2 grid gap-2 text-sm text-ink-700 sm:grid-cols-3">
                <li class="flex gap-2"><x-lucide-video class="mt-0.5 size-4 shrink-0 text-brand-600" /><span><b class="text-ink-900">Meetings and webinars.</b> In the Studio, add <b>Deck</b>. Move it and make it bigger or smaller; change slides with the arrows. Everyone sees it, and it is in your recording.</span></li>
                <li class="flex gap-2"><x-lucide-expand class="mt-0.5 size-4 shrink-0 text-brand-600" /><span><b class="text-ink-900">Bigger for viewers.</b> People in the meeting can open the slides full size on their own screen, like a shared screen.</span></li>
                <li class="flex gap-2"><x-lucide-scissors class="mt-0.5 size-4 shrink-0 text-brand-600" /><span><b class="text-ink-900">The video editor.</b> Add a deck as a layer, choose its slides and how long each one shows.</span></li>
            </ul>
        </x-ui.card>

        <x-ui.modal name="new-deck" title="New deck" max-width="max-w-3xl">
            <form class="space-y-5" x-on:submit.prevent="create()">
                <div>
                    <label class="field-label" for="deckName">Name</label>
                    <input id="deckName" class="field" x-model="form.name" maxlength="120" placeholder="e.g. Product launch" autocomplete="off">
                </div>
                <div>
                    <p class="field-label">Size</p>
                    <div class="flex flex-wrap gap-2">
                        <template x-for="(s, key) in sizes" :key="key">
                            <button type="button" class="flex items-center gap-2 rounded-xl border px-3 py-2 text-sm font-semibold transition" :class="form.size === key ? 'border-brand-500 bg-brand-50 text-brand-800 ring-2 ring-brand-200' : 'border-ink-200 text-ink-700 hover:border-ink-300'" x-on:click="form.size = key" :data-pick-size="key">
                                <span class="block rounded-[3px] border-2 border-current" :style="shapeStyle(s.width, s.height, 18)"></span>
                                <span x-text="s.label"></span>
                            </button>
                        </template>
                        <button type="button" class="flex items-center gap-2 rounded-xl border px-3 py-2 text-sm font-semibold transition" :class="form.size === 'custom' ? 'border-brand-500 bg-brand-50 text-brand-800 ring-2 ring-brand-200' : 'border-ink-200 text-ink-700 hover:border-ink-300'" x-on:click="form.size = 'custom'"><x-lucide-ruler class="size-4" /> Your own</button>
                    </div>
                    <p class="mt-2 text-xs text-ink-500" x-show="form.size !== 'custom'" x-text="sizes[form.size] ? sizes[form.size].hint + ' · ' + sizes[form.size].width + ' × ' + sizes[form.size].height + ' pixels' : ''"></p>
                    <div class="mt-2 flex flex-wrap items-center gap-2" x-show="form.size === 'custom'">
                        <input type="number" class="field h-10 w-28" min="320" max="3840" x-model.number="form.width" aria-label="Width in pixels">
                        <span class="text-ink-500">×</span>
                        <input type="number" class="field h-10 w-28" min="320" max="3840" x-model.number="form.height" aria-label="Height in pixels">
                        <span class="text-xs text-ink-500">pixels, 320 to 3840 each way</span>
                    </div>
                </div>
                <div>
                    <p class="field-label">Start with</p>
                    <div class="relative">
                        <div class="grid max-h-[46vh] content-start gap-3 overflow-y-auto p-1" :class="lookCols()" x-on:scroll.passive="atEnd = $el.scrollTop + $el.clientHeight >= $el.scrollHeight - 4" x-effect="void open; void form.size; void form.width; void form.height; setTimeout(() => atEnd = $el.scrollHeight > 0 && $el.scrollTop + $el.clientHeight >= $el.scrollHeight - 4, 80)" data-looks>
                            <button type="button" class="flex min-w-0 flex-col gap-1.5 rounded-2xl p-1.5 text-left transition" :class="form.theme === '' ? 'bg-brand-50 ring-2 ring-brand-500' : 'hover:bg-ink-50'" x-on:click="form.theme = ''" data-theme="">
                                <span class="grid w-full place-items-center rounded-xl border border-ink-200 bg-white" :style="frameStyle()"><x-lucide-file-plus class="size-6 text-ink-300" aria-hidden="true" /></span>
                                <span class="px-0.5 text-xs font-semibold text-ink-800">Blank</span>
                            </button>
                            <template x-for="t in themes" :key="t.key">
                                <button type="button" class="flex min-w-0 flex-col gap-1.5 rounded-2xl p-1.5 text-left transition" :class="form.theme === t.key ? 'bg-brand-50 ring-2 ring-brand-500' : 'hover:bg-ink-50'" x-on:click="form.theme = t.key" :data-theme="t.key">
                                    <span class="grid w-full place-items-center overflow-hidden rounded-xl bg-ink-100 ring-1 ring-ink-200/70 [container-type:size]" :style="frameStyle()">
                                        <canvas class="block" :style="fitStyle(...sizeOf())" x-effect="drawStarter($el, t.key, form.size, form.width, form.height, open)"></canvas>
                                    </span>
                                    <span class="truncate px-0.5 text-xs font-semibold text-ink-800" x-text="t.name"></span>
                                </button>
                            </template>
                        </div>
                        {{-- more looks below: a soft edge instead of a hard cut --}}
                        <div class="pointer-events-none absolute inset-x-0 bottom-0 h-10 rounded-b-xl bg-gradient-to-t from-white to-white/0 transition-opacity" :class="atEnd ? 'opacity-0' : 'opacity-100'" aria-hidden="true"></div>
                    </div>
                    <p class="mt-2 text-xs text-ink-500"><span x-text="(themes.length + 1) + ' to pick from; scroll for more.'" x-show="!atEnd"></span> A look gives you 4 slides to start: a title, a list, a picture and a thank-you. You can add 400 more ready-made slides inside the deck.</p>
                </div>
                <p class="text-sm text-red-600" x-show="error" x-text="error" role="alert"></p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'new-deck')">Cancel</button>
                    <button type="submit" class="btn btn-primary" :disabled="busy" data-make-deck><x-lucide-check class="size-4" /> <span x-text="busy ? 'Making it…' : 'Make the deck'"></span></button>
                </div>
            </form>
        </x-ui.modal>

        <x-ui.modal name="rename-deck" title="Rename the deck">
            <form class="space-y-4" x-on:submit.prevent="saveName()">
                <input class="field" x-model="renaming.name" maxlength="120" required aria-label="Name" x-ref="renameField">
                <p class="text-sm text-red-600" x-show="error" x-text="error" role="alert"></p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'rename-deck')">Cancel</button>
                    <button type="submit" class="btn btn-primary" :disabled="busy"><x-lucide-check class="size-4" /> Save</button>
                </div>
            </form>
        </x-ui.modal>
    </div>

    <script>
        window.MEETLY_DECK_BRAND = @js($brand);
    </script>
    <script src="{{ $v('deck-app/js/deck-render.js') }}"></script>
    <script src="{{ $v('deck-app/js/deck-library.js') }}"></script>
    <script>
        window.decksPage = (initial) => ({
            ...Meetly.pages(12),
            items: initial.decks,
            sizes: initial.sizes,
            max: initial.max,
            themes: (window.MeetlyDeck && MeetlyDeck.library ? MeetlyDeck.library.THEMES : []).map((t) => ({ key: t.key, name: t.name })),
            find: '',
            form: { name: '', size: 'desktop', width: 1920, height: 1080, theme: 'brand' },
            open: 0,
            atEnd: false,
            renaming: { id: null, name: '' },
            busy: false,
            error: '',
            tick: 0,
            init() {
                this.$watch('find', () => this.firstPage());
                // a picture or a font of a slide arrived: draw the cards again
                if (window.MeetlyDeck) MeetlyDeck.onChange(() => { this.tick++; });
            },
            shown() {
                const q = this.find.trim().toLowerCase();
                return q ? this.items.filter((d) => d.name.toLowerCase().includes(q)) : this.items;
            },
            shapeStyle(w, h, box) {
                const k = box / Math.max(w, h);
                return 'width:' + Math.round(w * k) + 'px;height:' + Math.round(h * k) + 'px';
            },
            /** A slide picture as big as its frame allows, in its own shape (the frame is a size container). */
            fitStyle(w, h) {
                const ar = (Number(w) || 16) / (Number(h) || 9);
                return 'aspect-ratio:' + ar + ';width:min(100cqw, calc(100cqh * ' + ar.toFixed(4) + '));height:auto;max-width:100%';
            },
            /** The New deck window's frames take the deck's shape (a very wide or very tall own size is shown whole inside). */
            frameStyle() {
                const [w, h] = this.sizeOf();
                return 'aspect-ratio:' + Math.max(9 / 16, Math.min(21 / 9, w / h)).toFixed(4);
            },
            /** Fewer, wider columns for wide decks; more for tall ones, so the pictures stay a readable size. */
            lookCols() {
                const [w, h] = this.sizeOf();
                const ar = w / h;
                if (ar >= 1.25) return 'grid-cols-2 sm:grid-cols-4 md:grid-cols-5';
                if (ar > 0.8) return 'grid-cols-3 sm:grid-cols-5 md:grid-cols-6';
                return 'grid-cols-3 sm:grid-cols-6 md:grid-cols-7';
            },
            draw(canvas, d) {
                void this.tick;
                if (!window.MeetlyDeck) return;
                MeetlyDeck.thumb({ id: d.id, w: d.width, h: d.height, version: d.version, doc: { slides: d.first ? [d.first] : [] } }, 0, 420, canvas);
            },
            sizeOf() {
                if (this.form.size === 'custom') {
                    const side = (n) => Math.max(320, Math.min(3840, Math.round(Number(n) || 0)));
                    return [side(this.form.width), side(this.form.height)];
                }
                const s = this.sizes[this.form.size] || this.sizes.desktop;
                return [s.width, s.height];
            },
            drawStarter(canvas, key, size, w, h, open) {
                void this.tick;
                if (!window.MeetlyDeck || !open) return;
                const [W, H] = this.sizeOf();
                const doc = MeetlyDeck.library.starter(key, W, H);
                MeetlyDeck.thumb({ w: W, h: H, doc: { slides: [doc.slides[0]] } }, 0, 260, canvas);
            },
            start(size) {
                this.error = '';
                this.form.name = '';
                this.form.size = size;
                if (size !== 'custom' && this.sizes[size]) {
                    this.form.width = this.sizes[size].width;
                    this.form.height = this.sizes[size].height;
                }
                this.open++;
                this.$dispatch('open-modal', 'new-deck');
            },
            async send(method, url, body) {
                const res = await fetch(url, {
                    method,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                    body: body ? JSON.stringify(body) : undefined,
                });
                const data = await res.json().catch(() => null);
                if (!res.ok || !data || data.success === false) throw new Error((data && data.message) || 'Something went wrong. Try again.');
                return data;
            },
            async create() {
                this.busy = true;
                this.error = '';
                try {
                    const [W, H] = this.sizeOf();
                    const body = { name: this.form.name, size: this.form.size };
                    if (this.form.size === 'custom') {
                        body.width = W;
                        body.height = H;
                    }
                    if (this.form.theme && window.MeetlyDeck) body.doc = MeetlyDeck.library.starter(this.form.theme, W, H);
                    const data = await this.send('POST', initial.urls.store, body);
                    window.location.href = data.data.editUrl;
                } catch (err) {
                    this.error = err.message;
                    this.busy = false;
                }
            },
            rename(d) {
                this.error = '';
                this.renaming = { id: d.id, name: d.name };
                this.$dispatch('open-modal', 'rename-deck');
                this.$nextTick(() => this.$refs.renameField && this.$refs.renameField.select());
            },
            async saveName() {
                this.busy = true;
                this.error = '';
                try {
                    const data = await this.send('PUT', initial.urls.one + '/' + this.renaming.id, { name: this.renaming.name });
                    const i = this.items.findIndex((x) => x.id === data.data.id);
                    if (i >= 0) this.items.splice(i, 1, Object.assign({}, this.items[i], data.data, { first: this.items[i].first }));
                    this.$dispatch('close-modal', 'rename-deck');
                    Meetly.toast('Renamed.');
                } catch (err) {
                    this.error = err.message;
                } finally {
                    this.busy = false;
                }
            },
            async duplicate(d) {
                try {
                    const data = await this.send('POST', initial.urls.one + '/' + d.id + '/duplicate');
                    this.items.unshift(data.data);
                    Meetly.toast('Copied: “' + data.data.name + '”.');
                } catch (err) {
                    Meetly.toast(err.message, 'error');
                }
            },
            async remove(d) {
                if (!confirm('Delete “' + d.name + '”? Its slides are gone for good, and meetings that show it stop showing it.')) return;
                try {
                    await this.send('DELETE', initial.urls.one + '/' + d.id);
                    this.items = this.items.filter((x) => x.id !== d.id);
                    Meetly.toast('Deck deleted.');
                } catch (err) {
                    Meetly.toast(err.message, 'error');
                }
            },
        });
    </script>
</x-layouts.app>
