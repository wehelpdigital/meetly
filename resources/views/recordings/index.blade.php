{{--
    The recordings list (RecordingController@index): every recording the
    signed-in user made, as cards or rows. Recordings are saved on the host's
    computer, in the folder chosen there, and never uploaded: the list says
    which meeting each one is of, when and how long, so the host can tell the
    files apart. Search and sort run in the page (Alpine); while a recording is
    still being made or saved, the rows refresh from recordings.list every 8
    seconds. Edit opens the video editor (VideoEditorController), which works
    on the file on this computer.
--}}
@php
    $config = ['rows' => $rows, 'list' => route('recordings.list')];
@endphp
<x-layouts.app title="Recordings" heading="Recordings" :subheading="'Every meeting you recorded. Recordings are saved on your computer, in the folder you choose when you press Record'.($drive ? ', and a copy goes to your '.$drive->label().'.' : '.')">
    @if ($drive || $cloudOffered)
        <x-slot:actions>
            <a href="{{ route('cloud.index') }}" class="btn btn-light" data-cloud-settings><x-lucide-cloud-upload class="size-4" /> {{ $drive ? $drive->label() : 'Save to Google Drive or Dropbox' }}</a>
        </x-slot:actions>
    @endif
    <div x-data="recordingLibrary(@js($config))" x-init="start()" class="space-y-6">
        {{-- Empty list --}}
        <template x-if="!rows.length">
            <div class="card flex flex-col items-center px-6 py-16 text-center">
                <span class="relative grid size-20 place-items-center rounded-3xl bg-gradient-to-br from-brand-500 to-brand-700 text-white shadow-glow">
                    <x-lucide-clapperboard class="size-9" />
                    <span class="absolute -top-1 -right-1 grid size-6 place-items-center rounded-full bg-accent-500 ring-4 ring-white"><span class="size-2 rounded-full bg-white"></span></span>
                </span>
                <h2 class="mt-6 text-xl font-extrabold text-ink-900">No recordings yet</h2>
                <p class="mt-2 max-w-md text-ink-600">Start a meeting and press <strong>Record</strong>. It is saved on your computer, in a folder you choose (Videos, say), and listed here.</p>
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
                        <div class="group relative flex">
                            <a :href="r.url" class="card flex w-full flex-col overflow-hidden transition hover:shadow-lift focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:outline-none">
                                <div class="relative grid aspect-video place-items-center overflow-hidden bg-gradient-to-br from-ink-800 to-brand-950 text-white/40">
                                    <x-lucide-clapperboard class="size-10" />
                                    <span x-show="r.duration" class="absolute right-2.5 bottom-2.5 rounded-md bg-ink-950/75 px-1.5 py-0.5 text-xs font-semibold text-white tabular-nums" x-text="r.duration"></span>
                                    <span class="absolute top-2.5 left-2.5 badge" :class="statusClass(r.status)">
                                        <span x-show="r.status === 'recording'" class="live-dot"></span>
                                        <span x-show="r.status === 'saving'"><x-lucide-loader-circle class="size-3.5 animate-spin" /></span>
                                        <span x-show="r.status === 'failed'"><x-lucide-circle-alert class="size-3.5" /></span>
                                        <span x-show="r.status === 'local'"><x-lucide-hard-drive class="size-3.5" /></span>
                                        <span x-text="statusLabel(r.status)"></span>
                                    </span>
                                </div>
                                <div class="flex flex-1 flex-col p-4">
                                    <h3 class="line-clamp-2 font-bold text-ink-900 group-hover:text-brand-700" x-text="r.title"></h3>
                                    <p class="mt-1 truncate text-sm text-ink-500"><span x-text="r.meeting || 'Meeting'"></span> · <span x-text="r.date"></span></p>
                                    <p x-show="r.status === 'local'" x-cloak class="mt-2 text-xs text-ink-500" :title="r.error || ''" x-text="localHint"></p>
                                    <p x-show="r.cloud" x-cloak class="mt-1 text-xs font-semibold" :class="cloudClass(r.cloud)" :title="r.cloud && r.cloud.error || ''" x-text="cloudLabel(r.cloud)"></p>
                                </div>
                            </a>
                            <a x-show="r.edit" :href="r.edit" class="btn btn-light btn-sm absolute top-2 right-2 hidden shadow-soft sm:inline-flex" data-edit-video><x-lucide-scissors class="size-4" /> Edit</a>
                        </div>
                    </template>
                </div>

                {{-- List --}}
                <div x-show="view === 'list'" x-cloak class="card divide-y divide-ink-100 overflow-hidden">
                    <template x-for="r in shown" :key="r.id">
                        <div class="flex items-center transition hover:bg-ink-50">
                            <a :href="r.url" class="flex min-w-0 flex-1 items-center gap-4 p-3 sm:p-4">
                                <div class="relative grid aspect-video w-28 shrink-0 place-items-center overflow-hidden rounded-xl bg-gradient-to-br from-ink-800 to-brand-950 text-white/40 sm:w-36">
                                    <x-lucide-clapperboard class="size-6" />
                                    <span x-show="r.duration" class="absolute right-1.5 bottom-1.5 rounded bg-ink-950/75 px-1 text-[11px] font-semibold text-white tabular-nums" x-text="r.duration"></span>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate font-bold text-ink-900" x-text="r.title"></p>
                                    <p class="truncate text-sm text-ink-500"><span x-text="r.meeting || 'Meeting'"></span> · <span x-text="r.date"></span></p>
                                    <p x-show="r.status === 'local'" x-cloak class="truncate text-xs text-ink-500" :title="r.error || ''" x-text="localHint"></p>
                                    <div class="mt-1.5 flex flex-wrap gap-1.5">
                                        <span class="badge" :class="statusClass(r.status)" x-text="statusLabel(r.status)"></span>
                                        <span x-show="r.cloud" x-cloak class="badge bg-white ring-1 ring-ink-200" :class="cloudClass(r.cloud)" x-text="cloudLabel(r.cloud)"></span>
                                    </div>
                                </div>
                            </a>
                            <a x-show="r.edit" :href="r.edit" class="btn btn-light btn-sm hidden shrink-0 sm:inline-flex" data-edit-video><x-lucide-scissors class="size-4" /> Edit</a>
                            <x-lucide-chevron-right class="mx-4 hidden size-5 shrink-0 text-ink-300 sm:block" />
                        </div>
                    </template>
                </div>
            </div>
        </template>
    </div>

    <x-slot:scripts>
        <script>
            /**
             * The recordings list: search (title, meeting, date), sort, grid / list
             * (remembered in this browser), and a refresh every 8 s while a
             * recording is still being made or saved.
             */
            window.recordingLibrary = function (config) {
                return {
                    rows: config.rows || [],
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
                            title: (a, b) => a.title.localeCompare(b.title),
                        };
                        return list.sort(by[this.sort] || by.new);
                    },
                    localHint: 'Saved on the computer that recorded it, in the folder chosen there.',
                    cloudLabel(c) {
                        if (!c) return '';
                        return { saved: 'In your ' + c.name, uploading: 'Being sent to ' + c.name, failed: 'Not in your ' + c.name + ' yet' }[c.status] || '';
                    },
                    cloudClass(c) {
                        return { saved: 'text-emerald-700', uploading: 'text-amber-700', failed: 'text-red-700' }[(c && c.status) || ''] || 'text-ink-500';
                    },
                    statusLabel(s) {
                        return { recording: 'Recording', saving: 'Saving', local: 'On your computer', failed: 'Failed', uploaded: 'Uploaded before' }[s] || s;
                    },
                    statusClass(s) {
                        return {
                            recording: 'bg-accent-500 text-white',
                            saving: 'bg-amber-100 text-amber-800',
                            local: 'bg-ink-800 text-white',
                            failed: 'bg-red-600 text-white',
                        }[s] || 'bg-ink-100 text-ink-700';
                    },
                    poll() {
                        clearTimeout(this.timer);
                        if (!this.rows.some((r) => r.status === 'recording' || r.status === 'saving' || (r.cloud && r.cloud.status === 'uploading'))) return;
                        this.timer = setTimeout(async () => {
                            try {
                                const res = await window.Meetly.api('GET', config.list);
                                this.rows = res.data.rows;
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
