{{--
    The recordings library (RecordingController@index): every recording the
    signed-in user made, as cards or rows. Search and sort run in the page
    (Alpine); while a recording is saving or a transcript / AI pass / summary is
    on its way, the rows refresh from recordings.list every 8 seconds. A
    recording that is not uploaded (status local: kept on the host's computer,
    or its upload failed) says so, with no spinner, and how to upload it.
--}}
@php
    $config = ['rows' => $rows, 'storage' => $storage, 'list' => route('recordings.list')];
@endphp
<x-layouts.app title="Recordings" heading="Recordings" subheading="Every meeting you recorded and uploaded, with its transcript, AI summary and highlight clips.">
    <div x-data="recordingLibrary(@js($config))" x-init="start()" class="space-y-6">
        {{-- Storage meter --}}
        <div class="card flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 flex-1 items-center gap-4">
                <span class="hidden size-11 shrink-0 place-items-center sm:grid rounded-2xl bg-brand-50 text-brand-600 ring-1 ring-brand-100"><x-lucide-hard-drive class="size-5" /></span>
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                        <p class="text-sm font-bold text-ink-900">Storage</p>
                        <p class="text-sm text-ink-600"><span class="font-semibold text-ink-900" x-text="storage.usedLabel"></span> of <span x-text="storage.capLabel"></span> used · {{ $plan['name'] }} plan</p>
                    </div>
                    <div class="mt-2 h-2.5 overflow-hidden rounded-full bg-ink-100" role="progressbar" aria-label="Storage used" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="storage.percent">
                        <div class="h-full rounded-full transition-all duration-500" :class="storage.percent >= 95 ? 'bg-red-500' : (storage.percent >= 80 ? 'bg-amber-500' : 'bg-brand-600')" :style="'width:' + Math.max(storage.percent, storage.used > 0 ? 2 : 0) + '%'"></div>
                    </div>
                    <p class="mt-1.5 text-xs text-ink-500" x-show="storage.percent < 80">Deleting a recording deletes its video, audio, edited copy and saved clips, and frees the space at once.</p>
                    <p class="mt-1.5 text-xs font-semibold text-amber-700" x-show="storage.percent >= 80 && storage.percent < 100" x-cloak>Your storage is almost full. Delete old recordings or add more space.</p>
                    <p class="mt-1.5 text-xs font-semibold text-red-700" x-show="storage.percent >= 100" x-cloak>Your storage is full, so new recordings can't be saved. Delete old recordings or add more space.</p>
                </div>
            </div>
            @if (\App\Support\Plans::hasUpgradeFrom($plan['key']))
                <a href="{{ route('billing.index') }}#plans" class="btn btn-light btn-sm shrink-0 self-start sm:self-center"><x-lucide-crown class="size-4 text-brand-600" /> More storage</a>
            @elseif (\App\Support\PaidFeatures::allows(auth()->user(), 'storageBoost'))
                <a href="{{ route('billing.index') }}#storage" class="btn btn-light btn-sm shrink-0 self-start sm:self-center"><x-lucide-hard-drive class="size-4 text-brand-600" /> Add storage</a>
            @endif
        </div>

        {{-- Empty library --}}
        <template x-if="!rows.length">
            <div class="card flex flex-col items-center px-6 py-16 text-center">
                <span class="relative grid size-20 place-items-center rounded-3xl bg-gradient-to-br from-brand-500 to-brand-700 text-white shadow-glow">
                    <x-lucide-clapperboard class="size-9" />
                    <span class="absolute -top-1 -right-1 grid size-6 place-items-center rounded-full bg-accent-500 ring-4 ring-white"><span class="size-2 rounded-full bg-white"></span></span>
                </span>
                <h2 class="mt-6 text-xl font-extrabold text-ink-900">No recordings yet</h2>
                <p class="mt-2 max-w-md text-ink-600">Start a meeting and press <strong>Record</strong>. When you stop, it is saved on your computer and you choose whether to upload it here. Then make a transcript, an AI summary and highlight clips whenever you like.</p>
                <div class="mt-6 flex flex-wrap justify-center gap-3">
                    <form method="POST" action="{{ route('meetings.instant') }}">
                        @csrf
                        <button type="submit" class="btn btn-primary"><x-lucide-video class="size-4" /> Start a meeting</button>
                    </form>
                    <a href="{{ route('meetings.index') }}" class="btn btn-light"><x-lucide-calendar class="size-4" /> Your meetings</a>
                </div>
            </div>
        </template>

        <template x-if="rows.length">
            <div class="space-y-4">
                {{-- Toolbar: search, sort, grid / list --}}
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <div class="relative flex-1">
                        <x-lucide-search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-ink-400" />
                        <input type="search" x-model.debounce.150ms="q" class="field pl-10" placeholder="Search by title, meeting or date" aria-label="Search recordings">
                    </div>
                    <div class="flex items-center gap-2">
                        <label for="rec-sort" class="sr-only">Sort</label>
                        <select id="rec-sort" x-model="sort" class="field w-auto py-2.5 pr-9">
                            <option value="new">Newest first</option>
                            <option value="old">Oldest first</option>
                            <option value="long">Longest</option>
                            <option value="big">Biggest</option>
                            <option value="title">Title A–Z</option>
                        </select>
                        <div class="flex rounded-xl bg-white p-1 ring-1 ring-ink-200" role="group" aria-label="View">
                            <button type="button" class="grid size-9 place-items-center rounded-lg transition" :class="view === 'grid' ? 'bg-brand-50 text-brand-700' : 'text-ink-500 hover:text-ink-900'" x-on:click="setView('grid')" :aria-pressed="view === 'grid'" aria-label="Grid"><x-lucide-layout-grid class="size-4" /></button>
                            <button type="button" class="grid size-9 place-items-center rounded-lg transition" :class="view === 'list' ? 'bg-brand-50 text-brand-700' : 'text-ink-500 hover:text-ink-900'" x-on:click="setView('list')" :aria-pressed="view === 'list'" aria-label="List"><x-lucide-list class="size-4" /></button>
                        </div>
                    </div>
                </div>

                <p class="text-sm text-ink-500" x-show="q" x-cloak><span x-text="shown.length"></span> of <span x-text="rows.length"></span> recordings match “<span x-text="q"></span>”</p>

                <div x-show="!shown.length" x-cloak class="card px-6 py-12 text-center">
                    <p class="font-semibold text-ink-900">Nothing matches “<span x-text="q"></span>”.</p>
                    <button type="button" class="btn btn-ghost btn-sm mt-3" x-on:click="q = ''">Clear the search</button>
                </div>

                {{-- Grid --}}
                <div x-show="view === 'grid'" class="grid gap-5 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                    <template x-for="r in shown" :key="r.id">
                        <a :href="r.url" class="group card flex flex-col overflow-hidden transition hover:-translate-y-0.5 hover:shadow-lift focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:outline-none">
                            <div class="relative aspect-video overflow-hidden bg-ink-900">
                                <template x-if="r.thumb"><img :src="r.thumb" alt="" loading="lazy" class="size-full object-cover transition duration-300 group-hover:scale-[1.03]"></template>
                                <template x-if="!r.thumb">
                                    <div class="grid size-full place-items-center bg-gradient-to-br from-ink-800 to-brand-950 text-white/40"><x-lucide-video class="size-10" /></div>
                                </template>
                                <span x-show="r.duration" class="absolute right-2.5 bottom-2.5 rounded-md bg-ink-950/75 px-1.5 py-0.5 text-xs font-semibold text-white tabular-nums" x-text="r.duration"></span>
                                <span x-show="r.status !== 'ready'" class="absolute top-2.5 left-2.5 badge" :class="statusClass(r.status)">
                                    <span x-show="r.status === 'recording'" class="live-dot"></span>
                                    <span x-show="r.status === 'uploading'"><x-lucide-loader-circle class="size-3.5 animate-spin" /></span>
                                    <span x-show="r.status === 'failed'"><x-lucide-circle-alert class="size-3.5" /></span>
                                    <span x-show="r.status === 'local'"><x-lucide-hard-drive class="size-3.5" /></span>
                                    <span x-text="statusLabel(r.status)"></span>
                                </span>
                                <span x-show="r.shared" class="absolute top-2.5 right-2.5 grid size-7 place-items-center rounded-full bg-white/90 text-brand-700" title="Shared"><x-lucide-globe class="size-4" /></span>
                            </div>
                            <div class="flex flex-1 flex-col p-4">
                                <h3 class="line-clamp-2 font-bold text-ink-900 group-hover:text-brand-700" x-text="r.title"></h3>
                                <p class="mt-1 truncate text-sm text-ink-500"><span x-text="r.meeting || 'Meeting'"></span> · <span x-text="r.date"></span></p>
                                <p x-show="r.status === 'local'" x-cloak class="mt-2 text-xs text-ink-500" :title="r.error || ''" x-text="localHint"></p>
                                <div class="mt-3 flex flex-wrap gap-1.5">
                                    <template x-for="b in badges(r)" :key="b.label"><span class="badge" :class="b.cls" x-text="b.label"></span></template>
                                </div>
                                <p class="mt-auto pt-3 text-xs text-ink-400" x-show="r.size" x-text="r.size"></p>
                            </div>
                        </a>
                    </template>
                </div>

                {{-- List --}}
                <div x-show="view === 'list'" x-cloak class="card divide-y divide-ink-100 overflow-hidden">
                    <template x-for="r in shown" :key="r.id">
                        <a :href="r.url" class="flex items-center gap-4 p-3 transition hover:bg-ink-50 sm:p-4">
                            <div class="relative aspect-video w-28 shrink-0 overflow-hidden rounded-xl bg-ink-900 sm:w-36">
                                <template x-if="r.thumb"><img :src="r.thumb" alt="" loading="lazy" class="size-full object-cover"></template>
                                <template x-if="!r.thumb"><div class="grid size-full place-items-center text-white/40"><x-lucide-video class="size-6" /></div></template>
                                <span x-show="r.duration" class="absolute right-1.5 bottom-1.5 rounded bg-ink-950/75 px-1 text-[11px] font-semibold text-white tabular-nums" x-text="r.duration"></span>
                            </div>
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-bold text-ink-900" x-text="r.title"></p>
                                <p class="truncate text-sm text-ink-500"><span x-text="r.meeting || 'Meeting'"></span> · <span x-text="r.date"></span><span x-show="r.size"> · <span x-text="r.size"></span></span></p>
                                <p x-show="r.status === 'local'" x-cloak class="truncate text-xs text-ink-500" :title="r.error || ''" x-text="localHint"></p>
                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                    <span x-show="r.status !== 'ready'" class="badge" :class="statusClass(r.status)" x-text="statusLabel(r.status)"></span>
                                    <template x-for="b in badges(r)" :key="b.label"><span class="badge" :class="b.cls" x-text="b.label"></span></template>
                                </div>
                            </div>
                            <x-lucide-chevron-right class="hidden size-5 shrink-0 text-ink-300 sm:block" />
                        </a>
                    </template>
                </div>
            </div>
        </template>
    </div>

    <x-slot:scripts>
        <script>
            /**
             * The library page: search (title, meeting, date), sort, grid / list
             * (remembered in this browser), and a refresh every 8 s while
             * anything is still saving or being transcribed / read by the AI.
             */
            window.recordingLibrary = function (config) {
                const busy = (s) => s === 'queued' || s === 'running';
                return {
                    rows: config.rows || [],
                    storage: config.storage,
                    q: '',
                    sort: 'new',
                    view: localStorage.getItem('meetly.recordings.view') === 'list' ? 'list' : 'grid',
                    timer: null,
                    start() {
                        this.poll();
                    },
                    setView(v) {
                        this.view = v;
                        localStorage.setItem('meetly.recordings.view', v);
                    },
                    get shown() {
                        const q = this.q.trim().toLowerCase();
                        const list = q
                            ? this.rows.filter((r) => [r.title, r.meeting, r.date].some((v) => String(v || '').toLowerCase().includes(q)))
                            : this.rows.slice();
                        const by = {
                            new: (a, b) => b.ts - a.ts || b.id - a.id,
                            old: (a, b) => a.ts - b.ts || a.id - b.id,
                            long: (a, b) => b.durationMs - a.durationMs,
                            big: (a, b) => b.sizeBytes - a.sizeBytes,
                            title: (a, b) => a.title.localeCompare(b.title),
                        };
                        return list.sort(by[this.sort] || by.new);
                    },
                    localHint: 'Saved on the computer that recorded it. Open the meeting room there to upload or download it.',
                    statusLabel(s) {
                        return { recording: 'Recording', uploading: 'Uploading', local: 'Not uploaded', failed: 'Failed', ready: 'Ready' }[s] || s;
                    },
                    statusClass(s) {
                        return {
                            recording: 'bg-accent-500 text-white',
                            uploading: 'bg-amber-100 text-amber-800',
                            local: 'bg-ink-800 text-white',
                            failed: 'bg-red-600 text-white',
                            ready: 'bg-emerald-50 text-emerald-700',
                        }[s] || 'bg-ink-100 text-ink-700';
                    },
                    badges(r) {
                        const out = [];
                        if (r.transcript === 'done') out.push({ label: 'Transcript', cls: 'bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100' });
                        else if (busy(r.transcript)) out.push({ label: 'Transcribing…', cls: 'bg-amber-50 text-amber-800 ring-1 ring-amber-200' });
                        else if (r.transcript === 'failed') out.push({ label: 'No transcript', cls: 'bg-red-50 text-red-700 ring-1 ring-red-100' });
                        if (r.summary === 'done' || r.ai === 'done') out.push({ label: 'AI summary', cls: 'bg-brand-50 text-brand-700 ring-1 ring-brand-100' });
                        else if (busy(r.summary)) out.push({ label: 'Summarizing…', cls: 'bg-brand-50 text-brand-700 ring-1 ring-brand-100' });
                        if (busy(r.ai)) out.push({ label: 'AI working…', cls: 'bg-brand-50 text-brand-700 ring-1 ring-brand-100' });
                        if (r.clips) out.push({ label: r.clips + (r.clips === 1 ? ' clip' : ' clips'), cls: 'bg-accent-50 text-accent-700 ring-1 ring-accent-100' });
                        if (r.edited) out.push({ label: 'Edited copy', cls: 'bg-ink-100 text-ink-700 ring-1 ring-ink-200' });
                        return out;
                    },
                    poll() {
                        clearTimeout(this.timer);
                        const working = this.rows.some((r) => r.status === 'recording' || r.status === 'uploading' || busy(r.transcript) || busy(r.ai) || busy(r.summary));
                        if (!working) return;
                        this.timer = setTimeout(async () => {
                            try {
                                const res = await window.Meetly.api('GET', config.list);
                                this.rows = res.data.rows;
                                this.storage = res.data.storage;
                            } catch (e) {
                                /* try again on the next round */
                            }
                            this.poll();
                        }, 8000);
                    },
                };
            };
        </script>
    </x-slot:scripts>
</x-layouts.app>
