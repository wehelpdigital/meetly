{{-- A pre-recorded webinar's Auto-pilot (meet.manage; MeetingManageController::autopilotState): products, calls to
     action, comments and banners at set moments of its video, so nobody has to press Show. Pick the moment on the
     video, add, set it up, save (JSON PUT meetings.autopilot). $autopilot: paid, video, seconds, cues, products, save. --}}
@php
    $anims = [['slide', 'Slide in'], ['rise', 'Rise up'], ['pop', 'Pop'], ['fade', 'Fade'], ['drop', 'Drop and bounce'], ['flip', 'Flip'], ['zoom', 'Zoom in'], ['spin', 'Spin in'], ['swing', 'Swing in'], ['elastic', 'Stretch'], ['glide', 'Glide across'], ['unfold', 'Unfold'], ['tilt', 'Tilt up'], ['roll', 'Roll in']];
    $badgeAnims = [['pulse', 'Pulse'], ['bounce', 'Bounce'], ['shake', 'Shake'], ['glow', 'Glow'], ['flash', 'Flash'], ['heartbeat', 'Heartbeat'], ['wiggle', 'Wiggle'], ['swing', 'Swing'], ['float', 'Float'], ['spin', 'Spin in'], ['stamp', 'Stamp'], ['zoom', 'Zoom'], ['rainbow', 'Rainbow'], ['jelly', 'Jelly'], ['still', 'No movement']];
    $choices = [
        'anims' => $anims,
        'badgeAnims' => $badgeAnims,
        'looks' => [['light', 'Light'], ['dark', 'Dark'], ['brand', 'Brand colour']],
        'pos' => [['br', 'Bottom right'], ['bl', 'Bottom left'], ['bc', 'Bottom centre'], ['tr', 'Top right'], ['tl', 'Top left'], ['tc', 'Top centre'], ['c', 'Centre']],
        'sizes' => [['s', 'Small'], ['m', 'Medium'], ['l', 'Large']],
        'productStyles' => [['card', 'Card'], ['banner', 'Banner across the bottom'], ['tag', 'Small tag']],
        'commentStyles' => [['card', 'Card'], ['bubble', 'Speech bubble'], ['strip', 'Strip across the bottom']],
        'commentSources' => [['meetly', 'The chat'], ['youtube', 'YouTube'], ['facebook', 'Facebook']],
        'ctaTypes' => [['subscribe', 'Subscribe'], ['like', 'Like'], ['comment', 'Comment'], ['follow', 'Follow us'], ['website', 'Website'], ['custom', 'Your own']],
        'bannerModes' => [['bar', 'A bar'], ['ticker', 'Scrolling ticker']],
        'durs' => [5, 8, 10, 15, 20, 30, 45, 60, 90, 120, 180, 300, 600],
        'kinds' => ['product' => 'Product', 'cta' => 'Call to action', 'comment' => 'Comment', 'banner' => 'Banner'],
    ];
@endphp
<div class="space-y-6" x-data="autopilotEditor(@js($autopilot), @js($choices))">
    <x-ui.card>
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0 max-w-2xl">
                <h2 class="text-lg font-bold text-ink-900">Auto-pilot</h2>
                <p class="mt-1 text-sm text-ink-600">Put products, calls to action, comments and banners at set moments of the video. They come on by themselves for everyone watching, while nobody hosts. Clicks and codes typed in the chat are counted as usual.</p>
            </div>
            <div class="flex items-center gap-2">
                <span class="text-xs font-semibold text-amber-700" x-show="dirty" x-cloak>Not saved yet</span>
                <button type="button" class="btn btn-primary" x-on:click="save()" :disabled="busy || !paid" data-autopilot-save><x-lucide-check class="size-4" /> <span x-text="busy ? 'Saving…' : 'Save'"></span></button>
            </div>
        </div>
        @unless ($autopilot['paid'])
            <p class="mt-4 flex items-start gap-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200"><x-lucide-sparkles class="mt-0.5 size-4 shrink-0" /> Pre-recorded webinars are on the Starter plan. <a href="{{ route('billing.index') }}#plans" class="font-semibold underline">See plans</a></p>
        @endunless
    </x-ui.card>

    @if (! $autopilot['video'])
        <x-ui.card class="text-center">
            <x-lucide-clapperboard class="mx-auto size-10 text-ink-300" aria-hidden="true" />
            <p class="mt-3 text-sm text-ink-600">Pick the webinar’s video first (Webinars › change it), then set its moments here.</p>
        </x-ui.card>
    @else
        <div class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
            <x-ui.card padding="p-4 sm:p-5" class="space-y-3 self-start xl:sticky xl:top-20">
                <video x-ref="video" class="aspect-video w-full rounded-xl bg-ink-900" controls preload="metadata" playsinline
                    src="{{ $autopilot['video']['url'] }}" @if ($autopilot['video']['poster']) poster="{{ $autopilot['video']['poster'] }}" @endif
                    x-on:timeupdate="now = $event.target.currentTime" x-on:seeked="now = $event.target.currentTime"></video>
                {{-- the moments along the video: click one to go there --}}
                <div class="relative h-7 rounded-lg bg-ink-100" x-on:click="seekBar($event)" title="Click to go to that moment" data-autopilot-bar>
                    <div class="pointer-events-none absolute inset-y-0 left-0 rounded-lg bg-brand-100" :style="'width:' + pct(now) + '%'"></div>
                    <template x-for="c in cues" :key="c.id">
                        <button type="button" class="absolute top-1 h-5 min-w-1.5 rounded" :class="kindClass(c.k) + (open === c.id ? ' ring-2 ring-ink-900' : '')"
                            :style="'left:' + pct(c.at) + '%;width:max(6px,' + (pct(c.at + c.dur) - pct(c.at)) + '%)'" x-on:click.stop="go(c)" :title="label(c)" :aria-label="'Go to ' + label(c)"></button>
                    </template>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <span class="font-semibold text-ink-900 tabular-nums" x-text="clock(now) + ' / ' + clock(seconds)"></span>
                    <span class="text-xs text-ink-500" x-show="onNow().length" x-text="'On now: ' + onNow().map((c) => label(c)).join(' · ')"></span>
                </div>
                <div>
                    <p class="text-xs font-semibold text-ink-500">Add at <span class="tabular-nums" x-text="clock(now)"></span>:</p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <button type="button" class="btn btn-light btn-sm" x-on:click="add('product')" :disabled="!products.length || cues.length >= max" :title="products.length ? '' : 'Add a product first'" data-add="product"><x-lucide-shopping-bag class="size-3.5 text-brand-600" /> Product</button>
                        <button type="button" class="btn btn-light btn-sm" x-on:click="add('cta')" :disabled="cues.length >= max" data-add="cta"><x-lucide-megaphone class="size-3.5 text-accent-600" /> Call to action</button>
                        <button type="button" class="btn btn-light btn-sm" x-on:click="add('comment')" :disabled="cues.length >= max" data-add="comment"><x-lucide-message-square-quote class="size-3.5 text-emerald-600" /> Comment</button>
                        <button type="button" class="btn btn-light btn-sm" x-on:click="add('banner')" :disabled="cues.length >= max" data-add="banner"><x-lucide-panel-bottom class="size-3.5 text-amber-600" /> Banner</button>
                    </div>
                    <p class="mt-2 text-xs text-ink-500" x-show="!products.length">No products yet: <a href="{{ $autopilot['productsPage'] }}" class="font-semibold text-brand-700 hover:underline">add one</a> to show it here.</p>
                </div>
            </x-ui.card>

            <div class="space-y-3">
                <template x-if="!cues.length">
                    <x-ui.card class="text-center">
                        <x-lucide-wand-sparkles class="mx-auto size-10 text-ink-300" aria-hidden="true" />
                        <p class="mt-3 text-sm text-ink-600">Nothing yet. Play the video, pause where something should come on, and press one of the Add buttons.</p>
                    </x-ui.card>
                </template>
                <template x-for="c in cues" :key="c.id">
                    <div class="card overflow-hidden" :data-cue="c.k">
                        <div class="flex items-center gap-3 px-4 py-3">
                            <span class="grid size-9 shrink-0 place-items-center rounded-xl text-white" :class="kindClass(c.k)">
                                <template x-if="c.k === 'product'"><x-lucide-shopping-bag class="size-4" /></template>
                                <template x-if="c.k === 'cta'"><x-lucide-megaphone class="size-4" /></template>
                                <template x-if="c.k === 'comment'"><x-lucide-message-square-quote class="size-4" /></template>
                                <template x-if="c.k === 'banner'"><x-lucide-panel-bottom class="size-4" /></template>
                            </span>
                            <button type="button" class="min-w-0 flex-1 text-left" x-on:click="open = open === c.id ? null : c.id">
                                <p class="truncate text-sm font-semibold text-ink-900" x-text="label(c)"></p>
                                <p class="text-xs text-ink-500 tabular-nums" x-text="clock(c.at) + ' – ' + clock(Math.min(seconds, c.at + c.dur)) + ' · ' + kinds[c.k]"></p>
                            </button>
                            <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="go(c)" title="Play from here"><x-lucide-play class="size-3.5" /></button>
                            <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="copy(c)" title="Copy it" :disabled="cues.length >= max"><x-lucide-copy class="size-3.5" /></button>
                            <button type="button" class="btn btn-ghost btn-sm px-2 text-red-600" x-on:click="remove(c)" :aria-label="'Remove ' + label(c)"><x-lucide-trash-2 class="size-3.5" /></button>
                        </div>
                        <div class="space-y-3 border-t border-ink-100 bg-ink-50/50 px-4 py-4" x-show="open === c.id" x-cloak x-on:input="touch()" x-on:change="touch()">
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="field-label">Comes on at</label>
                                    <div class="flex gap-2">
                                        <input class="field tabular-nums" :value="clock(c.at)" x-on:change="c.at = parseClock($event.target.value, c.at); sort()" aria-label="Comes on at (minutes:seconds)">
                                        <button type="button" class="btn btn-light btn-sm shrink-0" x-on:click="c.at = round(now); sort(); touch()" title="The video's moment now"><x-lucide-crosshair class="size-3.5" /> Now</button>
                                    </div>
                                </div>
                                <div>
                                    <label class="field-label">Stays</label>
                                    <select class="field" x-model.number="c.dur">
                                        <template x-for="d in durList(c)" :key="d"><option :value="d" :selected="d === c.dur" x-text="d < 60 ? d + ' seconds' : (d % 60 ? Math.floor(d / 60) + ' min ' + (d % 60) + ' s' : d / 60 + (d === 60 ? ' minute' : ' minutes'))"></option></template>
                                    </select>
                                </div>
                            </div>

                            {{-- a product --}}
                            <template x-if="c.k === 'product'">
                                <div class="space-y-3">
                                    <div>
                                        <label class="field-label">Product</label>
                                        <select class="field" x-model.number="c.pid">
                                            <template x-for="p in products" :key="p.id"><option :value="p.id" :selected="p.id === c.pid" x-text="p.name + (p.price ? ' · ' + p.price : '') + (p.code ? ' · ' + p.code : '')"></option></template>
                                        </select>
                                    </div>
                                    <div class="grid grid-cols-2 gap-3">
                                        <div><label class="field-label">Style</label><select class="field" x-model="c.style"><template x-for="[v, l] in choices.productStyles" :key="v"><option :value="v" :selected="v === c.style" x-text="l"></option></template></select></div>
                                        <div><label class="field-label">Colours</label><select class="field" x-model="c.look"><template x-for="[v, l] in choices.looks" :key="v"><option :value="v" :selected="v === c.look" x-text="l"></option></template></select></div>
                                        <div><label class="field-label">Comes in</label><select class="field" x-model="c.anim"><template x-for="[v, l] in choices.anims" :key="v"><option :value="v" :selected="v === c.anim" x-text="l"></option></template></select></div>
                                        <div><label class="field-label">Where</label><select class="field" x-model="c.pos"><template x-for="[v, l] in choices.pos" :key="v"><option :value="v" :selected="v === c.pos" x-text="l"></option></template></select></div>
                                        <div><label class="field-label">Size</label><select class="field" x-model="c.size"><template x-for="[v, l] in choices.sizes" :key="v"><option :value="v" :selected="v === c.size" x-text="l"></option></template></select></div>
                                        <div><label class="field-label">Limited-time price <span class="font-normal text-ink-500">(optional)</span></label><input class="field" x-model="c.sale" maxlength="40" placeholder="e.g. ₱499"></div>
                                        <div><label class="field-label">How many are left</label><select class="field" x-model.number="c.showStock"><option :value="1" :selected="c.showStock === 1">Show it</option><option :value="0" :selected="c.showStock === 0">Don’t show it</option></select></div>
                                        <div><label class="field-label">Its animation</label><select class="field" x-model="c.stockAnim"><template x-for="[v, l] in choices.badgeAnims" :key="v"><option :value="v" :selected="v === c.stockAnim" x-text="l"></option></template></select></div>
                                    </div>
                                    <p class="text-xs text-ink-500">A limited-time price shows with the normal one struck out and a countdown to when it goes. How many are left shows when you count it on the product.</p>
                                </div>
                            </template>

                            {{-- a call to action --}}
                            <template x-if="c.k === 'cta'">
                                <div class="space-y-3">
                                    <div class="grid grid-cols-2 gap-3">
                                        <div><label class="field-label">Kind</label><select class="field" x-model="c.t" x-on:change="ctaKind(c)"><template x-for="[v, l] in choices.ctaTypes" :key="v"><option :value="v" :selected="v === c.t" x-text="l"></option></template></select></div>
                                        <div x-show="c.t === 'custom'"><label class="field-label">Its emoji</label><input class="field" x-model="c.icon" maxlength="8" placeholder="🎁"></div>
                                    </div>
                                    <div><label class="field-label">Title</label><input class="field" x-model="c.title" maxlength="80"></div>
                                    <div x-show="c.t !== 'follow' && c.t !== 'website'"><label class="field-label">Second line</label><input class="field" x-model="c.sub" maxlength="120"></div>
                                    <div x-show="c.t === 'follow'"><label class="field-label">Your handle</label><input class="field" x-model="c.handle" maxlength="40" placeholder="@yourname"></div>
                                    <div x-show="c.t === 'website'"><label class="field-label">Website</label><input class="field" x-model="c.url" maxlength="80" placeholder="yourwebsite.com"></div>
                                    <div class="grid grid-cols-3 gap-3">
                                        <div><label class="field-label">Colours</label><select class="field" x-model="c.look"><template x-for="[v, l] in choices.looks" :key="v"><option :value="v" :selected="v === c.look" x-text="l"></option></template></select></div>
                                        <div><label class="field-label">Where</label><select class="field" x-model="c.pos"><template x-for="[v, l] in choices.pos" :key="v"><option :value="v" :selected="v === c.pos" x-text="l"></option></template></select></div>
                                        <div><label class="field-label">Size</label><select class="field" x-model="c.size"><template x-for="[v, l] in choices.sizes" :key="v"><option :value="v" :selected="v === c.size" x-text="l"></option></template></select></div>
                                    </div>
                                </div>
                            </template>

                            {{-- a comment --}}
                            <template x-if="c.k === 'comment'">
                                <div class="space-y-3">
                                    <div class="grid grid-cols-2 gap-3">
                                        <div><label class="field-label">Name</label><input class="field" x-model="c.name" maxlength="60" placeholder="e.g. Maria from Cebu"></div>
                                        <div><label class="field-label">Shows as from</label><select class="field" x-model="c.src"><template x-for="[v, l] in choices.commentSources" :key="v"><option :value="v" :selected="v === c.src" x-text="l"></option></template></select></div>
                                    </div>
                                    <div><label class="field-label">The comment</label><textarea class="field" rows="2" x-model="c.body" maxlength="300" placeholder="e.g. Love this! Where can I buy it?"></textarea></div>
                                    <div class="grid grid-cols-2 gap-3">
                                        <div><label class="field-label">Style</label><select class="field" x-model="c.style"><template x-for="[v, l] in choices.commentStyles" :key="v"><option :value="v" :selected="v === c.style" x-text="l"></option></template></select></div>
                                        <div><label class="field-label">Colours</label><select class="field" x-model="c.look"><template x-for="[v, l] in choices.looks" :key="v"><option :value="v" :selected="v === c.look" x-text="l"></option></template></select></div>
                                        <div><label class="field-label">Comes in</label><select class="field" x-model="c.anim"><template x-for="[v, l] in choices.anims" :key="v"><option :value="v" :selected="v === c.anim" x-text="l"></option></template></select></div>
                                        <div><label class="field-label">Where</label><select class="field" x-model="c.pos"><template x-for="[v, l] in choices.pos" :key="v"><option :value="v" :selected="v === c.pos" x-text="l"></option></template></select></div>
                                    </div>
                                </div>
                            </template>

                            {{-- a banner --}}
                            <template x-if="c.k === 'banner'">
                                <div class="space-y-3">
                                    <div><label class="field-label">Banner text</label><input class="field" x-model="c.text" maxlength="140" placeholder="e.g. 20% off everything tonight only"></div>
                                    <div><label class="field-label">Shows as</label><select class="field" x-model="c.mode"><template x-for="[v, l] in choices.bannerModes" :key="v"><option :value="v" :selected="v === c.mode" x-text="l"></option></template></select></div>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>
                <p class="text-xs text-ink-500" x-show="cues.length" x-text="cues.length + ' of ' + max + ' moments'"></p>
            </div>
        </div>
    @endif
</div>

<script>
    document.addEventListener('alpine:init', () => {
        /** The Auto-pilot tab: the cues along the video, added at the video's moment, changed, copied, removed and saved. */
        window.Alpine.data('autopilotEditor', (state, choices) => ({
            paid: state.paid,
            seconds: state.seconds || 0,
            products: state.products || [],
            cues: (state.cues || []).map((c) => Object.assign({}, c)),
            choices,
            kinds: choices.kinds,
            max: 60,
            now: 0,
            open: null,
            dirty: false,
            busy: false,
            n: 0,
            touch() {
                this.dirty = true;
            },
            round: (v) => Math.round(v * 10) / 10,
            clock(sec) {
                sec = Math.max(0, Math.floor(Number(sec) || 0));
                const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
                return (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(s).padStart(2, '0');
            },
            /** "1:05" or "65" or "1:02:03" in seconds (what it was when it does not read). */
            parseClock(text, was) {
                const parts = String(text).trim().split(':').map((x) => Number(x));
                if (!parts.length || parts.some((x) => !isFinite(x) || x < 0)) return was;
                const sec = parts.reduce((a, x) => a * 60 + x, 0);
                return this.round(Math.min(Math.max(0, this.seconds - 1), sec));
            },
            pct(sec) {
                return this.seconds ? Math.max(0, Math.min(100, (sec / this.seconds) * 100)) : 0;
            },
            kindClass: (k) => ({ product: 'bg-brand-600', cta: 'bg-accent-500', comment: 'bg-emerald-600', banner: 'bg-amber-500' })[k] || 'bg-ink-500',
            label(c) {
                if (c.k === 'product') {
                    const p = this.products.find((x) => x.id === c.pid);
                    return (p ? p.name : 'A product') + (c.sale ? ' at ' + c.sale : '');
                }
                if (c.k === 'cta') return (c.title || (this.choices.ctaTypes.find(([v]) => v === c.t) || [0, 'Call to action'])[1]);
                if (c.k === 'comment') return (c.name || 'Viewer') + ': ' + (c.body || '…');
                return c.text || 'Banner';
            },
            onNow() {
                return this.cues.filter((c) => this.now >= c.at && this.now < c.at + c.dur);
            },
            durList(c) {
                const list = c.k === 'cta' ? [5, 6, 8, 10, 12, 15, 20, 30] : this.choices.durs;
                return list.includes(c.dur) ? list : list.concat([c.dur]).sort((a, b) => a - b);
            },
            sort() {
                this.cues.sort((a, b) => a.at - b.at);
            },
            uid() {
                let id;
                do {
                    id = 'c' + Date.now().toString(36).slice(-4) + (this.n++).toString(36);
                } while (this.cues.some((c) => c.id === id));
                return id;
            },
            defaults(k) {
                const at = this.round(Math.min(Math.max(0, this.seconds - 1), this.now));
                const base = { id: this.uid(), k, at };
                if (k === 'product') return Object.assign(base, { dur: 30, pid: (this.products[0] || {}).id || 0, style: 'card', look: 'light', anim: 'slide', pos: 'br', size: 'm', showStock: 1, stockAnim: 'pulse', sale: '' });
                if (k === 'cta') return Object.assign(base, { dur: 8, t: 'like', title: 'Enjoying the show?', sub: 'Hit like, it really helps', handle: '', url: '', icon: '', look: 'light', pos: 'bl', size: 'm' });
                if (k === 'comment') return Object.assign(base, { dur: 12, name: '', body: '', src: 'meetly', style: 'card', look: 'light', anim: 'rise', pos: 'bl', size: 'm' });
                return Object.assign(base, { dur: 20, text: '', mode: 'bar' });
            },
            /** A call to action's words when its kind changes (only the ones still as they came). */
            ctaKind(c) {
                const words = {
                    subscribe: ['Subscribe', 'New videos every week'], like: ['Enjoying the show?', 'Hit like, it really helps'], comment: ['Leave a comment', 'Tell us what you think below'],
                    follow: ['Follow us', ''], website: ['Visit us at', ''], custom: ['Listen wherever you get podcasts', 'Search for us by name'],
                };
                const was = Object.values(words).some(([t]) => t === c.title);
                if (was || !c.title) [c.title, c.sub] = words[c.t] || ['', ''];
                if (c.t === 'follow' && !c.handle) c.handle = '@yourname';
                if (c.t === 'website' && !c.url) c.url = 'yourwebsite.com';
                if (c.t === 'custom' && !c.icon) c.icon = '🎧';
                c.dur = Math.min(30, Math.max(5, c.dur));
            },
            add(k) {
                if (this.cues.length >= this.max) return;
                const c = this.defaults(k);
                this.cues.push(c);
                this.sort();
                this.open = c.id;
                this.touch();
                if (this.$refs.video) this.$refs.video.pause();
            },
            copy(c) {
                if (this.cues.length >= this.max) return;
                const twin = Object.assign({}, c, { id: this.uid(), at: this.round(Math.min(this.seconds - 1, c.at + c.dur)) });
                this.cues.push(twin);
                this.sort();
                this.open = twin.id;
                this.touch();
            },
            remove(c) {
                this.cues = this.cues.filter((x) => x.id !== c.id);
                if (this.open === c.id) this.open = null;
                this.touch();
            },
            go(c) {
                const v = this.$refs.video;
                this.open = c.id;
                if (!v) return;
                v.currentTime = c.at;
                this.now = c.at;
            },
            seekBar(e) {
                const v = this.$refs.video, b = e.currentTarget.getBoundingClientRect();
                if (!v || !this.seconds) return;
                v.currentTime = Math.max(0, Math.min(this.seconds, ((e.clientX - b.left) / b.width) * this.seconds));
            },
            async save() {
                this.busy = true;
                try {
                    const data = await Meetly.api('PUT', state.save, { cues: this.cues });
                    this.cues = (data.data.cues || []).map((c) => Object.assign({}, c));
                    this.dirty = false;
                    Meetly.toast(data.message);
                } catch (e) {
                    Meetly.toast(e.message, 'error');
                } finally {
                    this.busy = false;
                }
            },
            init() {
                window.addEventListener('beforeunload', (e) => {
                    if (this.dirty) {
                        e.preventDefault();
                        e.returnValue = '';
                    }
                });
            },
        }));
    });
</script>
