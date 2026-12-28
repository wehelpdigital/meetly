{{--
    The recordings list (RecordingController@index): every recording the
    signed-in user made, as cards or rows. Recordings are saved on the host's
    computer, in the folder chosen there, and never uploaded: the list says
    which meeting each one is of, when and how long, so the host can tell the
    files apart. Search, sort and pages (24 a page: Meetly.pages) run in the page (Alpine); while a recording is
    still being made or saved, the rows refresh from recordings.list every 8
    seconds. Edit opens the video editor (VideoEditorController), which works
    on the file on this computer.

    In Chrome and Edge each recording's file is looked for on this computer
    (public/meet-app/js/meet-rec-files.js): a card shows a picture of the
    video when it is here, and a warning with Find it when it is not. Nothing
    of it is uploaded or told to the server.

    A recording found on this computer can be put online (meet-online.js): it
    is uploaded into the library (it counts toward the storage) and gets a link
    anyone can watch it at. The Online tab (#online) lists those videos: play,
    copy the link, embed code for other websites, delete (frees the space).
--}}
@php
    $config = ['rows' => $rows, 'list' => route('recordings.list'), 'online' => $online, 'put' => $putOnline];
@endphp
<x-layouts.app title="Recordings" heading="Recordings" :subheading="'Every meeting you recorded. Recordings are saved on your computer, in the folder you choose when you press Record'.($drive ? ', and a copy goes to your '.$drive->label().'.' : '.')">
    @if ($drive || $cloudOffered)
        <x-slot:actions>
            <a href="{{ route('cloud.index') }}" class="btn btn-light" data-cloud-settings><x-lucide-cloud-upload class="size-4" /> {{ $drive ? $drive->label() : 'Save to Google Drive or Dropbox' }}</a>
        </x-slot:actions>
    @endif
    <div x-data="recordingLibrary(@js($config))" x-init="start()" class="space-y-6">
        {{-- On your computer | Online --}}
        <div class="flex w-fit rounded-xl bg-white p-1 ring-1 ring-ink-200" role="tablist" aria-label="Where they are">
            <button type="button" role="tab" class="flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold transition" :class="tab === 'computer' ? 'bg-brand-50 text-brand-700' : 'text-ink-500 hover:text-ink-900'" :aria-selected="tab === 'computer'" x-on:click="setTab('computer')"><x-lucide-hard-drive class="size-4" /> On your computer</button>
            <button type="button" role="tab" class="flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold transition" :class="tab === 'online' ? 'bg-brand-50 text-brand-700' : 'text-ink-500 hover:text-ink-900'" :aria-selected="tab === 'online'" x-on:click="setTab('online')" data-online-tab><x-lucide-globe class="size-4" /> Online <span x-show="online.length" class="rounded-full bg-ink-100 px-1.5 text-xs text-ink-700" x-text="online.length"></span></button>
        </div>

        {{-- A video that doesn't fit, with where to add room --}}
        <div x-show="notice" x-cloak class="flex items-start gap-3 rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200" role="alert">
            <x-lucide-triangle-alert class="mt-0.5 size-4 shrink-0" />
            <p class="flex-1"><span x-text="notice"></span> <a :href="put.storageUrl" class="font-semibold underline">Add more storage under Billing</a></p>
            <button type="button" class="-m-1 rounded-lg p-1 hover:bg-amber-100" x-on:click="notice = ''" aria-label="Close"><x-lucide-x class="size-4" /></button>
        </div>

        @include('recordings.partials.online')

        {{-- Play: a video online, or a recording's file on this computer (read in this browser, never uploaded); Take a
             picture saves the moment it shows (meet-snap.js) --}}
        <template x-if="playing">
            <div class="fixed inset-0 z-50 m-0 flex items-center justify-center p-4 sm:p-8" role="dialog" aria-modal="true" :aria-label="playing.name" x-on:keydown.escape.window="stop()">
                <div class="absolute inset-0 bg-ink-950/80 backdrop-blur-sm" x-on:click="stop()"></div>
                <div class="relative w-full max-w-4xl">
                    <div class="mb-2 flex items-center justify-between gap-4 text-white">
                        <p class="truncate font-bold" x-text="playing.name"></p>
                        <div class="flex shrink-0 items-center gap-1">
                            <button type="button" class="flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-sm font-semibold hover:bg-white/10" x-on:click="snap($refs.playVideo)" title="Save the picture the video shows now" data-play-snap><x-lucide-camera class="size-4" /> Take a picture</button>
                            <button type="button" class="rounded-lg p-1.5 hover:bg-white/10" x-on:click="stop()" aria-label="Close"><x-lucide-x class="size-5" /></button>
                        </div>
                    </div>
                    <video x-ref="playVideo" class="aspect-video w-full rounded-2xl bg-black" :src="playing.fileUrl" :poster="playing.thumb || ''" controls autoplay playsinline crossorigin="anonymous" data-play-video></video>
                    <p x-show="playing.local" class="mt-2 text-xs text-white/70">Playing <span x-text="playing.file ? '“' + playing.file + '”' : 'the file'"></span> from this computer. Nothing is uploaded.</p>
                </div>
            </div>
        </template>

        <div x-show="tab === 'computer'" class="space-y-6">
        {{-- Empty list --}}
        <template x-if="!rows.length">
            <div class="card flex flex-col items-center px-6 py-16 text-center">
                <span class="relative grid size-20 place-items-center rounded-3xl bg-gradient-to-br from-brand-500 to-brand-700 text-white shadow-glow">
                    <x-lucide-clapperboard class="size-9" />
                    <span class="absolute -top-1 -right-1 grid size-6 place-items-center rounded-full bg-accent-500 ring-4 ring-(--lj-surface)"><span class="size-2 rounded-full bg-white"></span></span>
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
            <div class="scroll-mt-24 space-y-4" data-paged>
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

                {{-- The browser asks before the page may look in the recordings' folder --}}
                <div x-show="asking.length" x-cloak class="flex flex-col gap-3 rounded-2xl bg-brand-50 p-4 ring-1 ring-brand-100 sm:flex-row sm:items-center" data-files-ask>
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-white text-brand-700 ring-1 ring-brand-100"><x-lucide-folder-lock class="size-5" /></span>
                    <p class="flex-1 text-sm text-ink-700"><strong class="text-ink-900">Show your recordings here.</strong> Your browser needs your OK before LemonJuice can look in “<span x-text="asking.length ? asking[0].name : ''"></span>” on this computer. Then each recording shows a picture, and a missing file is marked. Nothing is uploaded.</p>
                    <button type="button" class="btn btn-primary btn-sm shrink-0" x-on:click="allowFiles()" data-files-allow><x-lucide-folder-open class="size-4" /> Allow</button>
                </div>

                {{-- Grid: a picture of each recording whose file is on this computer; a warning in its place when the file is not here --}}
                <div x-show="view === 'grid'" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-[repeat(auto-fill,minmax(14.5rem,1fr))]" data-rec-grid>
                    <template x-for="r in pageSlice(shown)" :key="r.id">
                        <div class="card group relative flex flex-col overflow-hidden transition hover:shadow-lift has-[a:focus-visible]:ring-2 has-[a:focus-visible]:ring-brand-500" :data-file="fileState(r)" data-rec-card>
                            <div class="relative aspect-video overflow-hidden bg-gradient-to-br from-ink-800 to-brand-950">
                                <template x-if="pic(r)">
                                    <img :src="pic(r)" alt="" class="absolute inset-0 size-full object-cover transition duration-300 group-hover:scale-[1.03]" data-rec-picture>
                                </template>
                                <template x-if="lost(r)">
                                    <div class="absolute inset-0 flex flex-col items-center justify-center gap-2 bg-[repeating-linear-gradient(135deg,#fef3c7_0_12px,#fffbeb_12px_24px)] px-3 text-center" data-rec-missing>
                                        <span class="grid size-10 place-items-center rounded-full bg-amber-400 text-amber-950 ring-4 ring-amber-200/70"><x-lucide-triangle-alert class="size-5" /></span>
                                        <p class="text-sm font-bold text-amber-950" x-text="fileOf(r).known ? 'File not found' : 'Not on this computer'"></p>
                                        <button type="button" class="btn btn-light btn-sm relative z-10 shadow-soft" x-on:click="findFile(r)" data-find-file><x-lucide-folder-search class="size-3.5" /> Find it</button>
                                    </div>
                                </template>
                                <div x-show="!pic(r) && !lost(r)" class="absolute inset-0 flex flex-col items-center justify-center gap-1.5 px-3 text-center text-white/40" :class="busy(r) && 'animate-pulse'">
                                    <x-lucide-folder-lock x-show="fileState(r) === 'permission'" class="size-8" />
                                    <x-lucide-clapperboard x-show="fileState(r) !== 'permission'" class="size-8" />
                                    <p x-show="placeholder(r)" class="text-[11px] font-medium text-white/65" x-text="placeholder(r)"></p>
                                </div>
                                <button type="button" x-show="canPlay(r) && !lost(r)" x-cloak class="absolute inset-0 z-10 m-auto grid size-12 place-items-center rounded-full bg-ink-950/60 text-white shadow-lift ring-1 ring-white/30 backdrop-blur-sm transition hover:scale-105 hover:bg-brand-600 focus-visible:outline-2 focus-visible:outline-white" x-on:click="playRec(r)" :aria-label="'Play ' + r.title" data-play-rec><x-lucide-play class="ml-0.5 size-5 fill-current" /></button>
                                <span x-show="r.duration && !lost(r)" class="absolute right-2 bottom-2 rounded-md bg-ink-950/75 px-1.5 py-0.5 text-[11px] font-semibold text-white tabular-nums" x-text="r.duration"></span>
                                <span x-show="!lost(r)" class="badge absolute top-2 left-2 shadow-sm" :class="badgeClass(r)">
                                    <span x-show="r.status === 'recording'" class="live-dot"></span>
                                    <span x-show="r.status === 'saving'"><x-lucide-loader-circle class="size-3.5 animate-spin" /></span>
                                    <span x-show="r.status === 'failed'"><x-lucide-circle-alert class="size-3.5" /></span>
                                    <span x-show="r.status === 'local'"><x-lucide-hard-drive class="size-3.5" /></span>
                                    <span x-text="badgeLabel(r)"></span>
                                </span>
                            </div>
                            <div class="flex flex-1 flex-col gap-0.5 p-3">
                                <h3 class="line-clamp-2 text-sm leading-snug font-bold text-ink-900 group-hover:text-brand-700"><a :href="r.url" class="after:absolute after:inset-0 focus-visible:outline-none" x-text="r.title"></a></h3>
                                <p class="truncate text-xs text-ink-500"><span x-text="r.meeting || 'Meeting'"></span> · <span x-text="r.date"></span></p>
                                <p x-show="fileLine(r)" x-cloak class="mt-1 line-clamp-2 text-xs" :class="lost(r) ? 'font-medium text-amber-800' : 'text-ink-500'" :title="fileLine(r)" x-text="fileLine(r)" data-file-line></p>
                                <p x-show="r.cloud" x-cloak class="text-xs font-semibold" :class="cloudClass(r.cloud)" :title="r.cloud && r.cloud.error || ''" x-text="cloudLabel(r.cloud)"></p>
                            </div>
                            <a x-show="r.edit" :href="r.edit" class="btn btn-light btn-sm absolute top-2 right-2 z-10 hidden shadow-soft sm:inline-flex" data-edit-video><x-lucide-scissors class="size-3.5" /> Edit</a>
                            @include('recordings.partials.put-online')
                        </div>
                    </template>
                </div>

                {{-- List --}}
                <div x-show="view === 'list'" x-cloak class="card divide-y divide-ink-100 overflow-hidden">
                    <template x-for="r in pageSlice(shown)" :key="r.id">
                        <div class="flex items-center gap-2 pr-3 transition hover:bg-ink-50 sm:pr-0" :data-file="fileState(r)">
                            <a :href="r.url" class="flex min-w-0 flex-1 items-center gap-4 p-3 sm:p-4">
                                <div class="relative grid aspect-video w-24 shrink-0 place-items-center overflow-hidden rounded-lg bg-gradient-to-br from-ink-800 to-brand-950 text-white/40 sm:w-32" x-bind:class="busy(r) && 'animate-pulse'">
                                    <template x-if="pic(r)">
                                        <img :src="pic(r)" alt="" class="absolute inset-0 size-full object-cover">
                                    </template>
                                    <template x-if="lost(r)">
                                        <div class="absolute inset-0 grid place-items-center bg-[repeating-linear-gradient(135deg,#fef3c7_0_8px,#fffbeb_8px_16px)] text-amber-600"><x-lucide-triangle-alert class="size-6" /></div>
                                    </template>
                                    <x-lucide-folder-lock x-show="!pic(r) && !lost(r) && fileState(r) === 'permission'" class="size-6" />
                                    <x-lucide-clapperboard x-show="!pic(r) && !lost(r) && fileState(r) !== 'permission'" class="size-6" />
                                    <span x-show="r.duration && !lost(r)" class="absolute right-1.5 bottom-1.5 rounded bg-ink-950/75 px-1 text-[11px] font-semibold text-white tabular-nums" x-text="r.duration"></span>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate font-bold text-ink-900" x-text="r.title"></p>
                                    <p class="truncate text-sm text-ink-500"><span x-text="r.meeting || 'Meeting'"></span> · <span x-text="r.date"></span></p>
                                    <p x-show="fileLine(r)" x-cloak class="truncate text-xs" :class="lost(r) ? 'font-medium text-amber-800' : 'text-ink-500'" :title="fileLine(r)" x-text="fileLine(r)"></p>
                                    <div class="mt-1.5 flex flex-wrap gap-1.5">
                                        <span class="badge" :class="badgeClass(r)" x-text="badgeLabel(r)"></span>
                                        <span x-show="r.cloud" x-cloak class="badge bg-white ring-1 ring-ink-200" :class="cloudClass(r.cloud)" x-text="cloudLabel(r.cloud)"></span>
                                    </div>
                                </div>
                            </a>
                            <button type="button" x-show="canPlay(r)" x-cloak class="btn btn-light btn-sm shrink-0" x-on:click="playRec(r)" data-play-rec><x-lucide-play class="size-4" /> Play</button>
                            <button type="button" x-show="lost(r)" x-cloak class="btn btn-light btn-sm shrink-0" x-on:click="findFile(r)" data-find-file><x-lucide-folder-search class="size-4" /> Find it</button>
                            <button type="button" x-show="canPut(r)" x-cloak class="btn btn-light btn-sm shrink-0" x-on:click="putOnline(r)" :disabled="sending[r.id] !== undefined" data-put-online>
                                <x-lucide-globe class="size-4" /> <span x-text="sending[r.id] !== undefined ? Math.round(sending[r.id] * 100) + '%' : 'Put online'"></span>
                            </button>
                            <a x-show="canShrink(r)" x-cloak :href="r.convert" class="btn btn-light btn-sm hidden shrink-0 sm:inline-flex" title="Make a smaller copy, or save it in another format (the video converter)" data-make-smaller><x-lucide-shrink class="size-4" /> Make smaller</a>
                            <a x-show="r.edit" :href="r.edit" class="btn btn-light btn-sm hidden shrink-0 sm:inline-flex" data-edit-video><x-lucide-scissors class="size-4" /> Edit</a>
                            <x-lucide-chevron-right class="mr-4 hidden size-5 shrink-0 text-ink-300 sm:block" aria-hidden="true" />
                        </div>
                    </template>
                </div>

                <x-ui.pager-local list="shown" noun="recording" />
            </div>
        </template>
        </div>
    </div>

    <x-slot:scripts>
        <script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-rec-files.js') }}"></script>
        <script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-snap.js') }}"></script>
        <script src="{{ \App\Services\Media\MediaStorage::versioned('studio-app/js/studio-core.js') }}"></script>
        <script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-online.js') }}"></script>
        <script>
            /**
             * The Online tab and Put online (meet-online.js): mixed into recordingLibrary. Plain values and
             * methods only (no getters), since they are copied in.
             */
            window.onlineVideos = function (config) {
                const Online = window.MeetlyOnline;
                return {
                    tab: 'computer',
                    online: config.online || [],
                    qOnline: '',
                    /** The videos online, those whose name holds every word of the Online tab's search. */
                    onlineShown() {
                        const words = this.qOnline.toLowerCase().split(/\s+/).filter(Boolean);
                        return words.length ? this.online.filter((v) => words.every((w) => String(v.name || '').toLowerCase().includes(w))) : this.online;
                    },
                    put: config.put,
                    sending: {}, // recording id → upload progress 0..1
                    notice: '',
                    playing: null,
                    embedding: null,
                    embedSize: 'responsive',
                    embedW: 640,
                    embedH: 360,
                    removing: null,
                    bytes: (n) => Online.bytes(n),
                    clock(seconds) {
                        seconds = Math.round(Number(seconds) || 0);
                        const h = Math.floor(seconds / 3600), m = Math.floor((seconds % 3600) / 60), s = seconds % 60;
                        return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s).padStart(2, '0');
                    },
                    setTab(tab) {
                        this.tab = tab;
                        history.replaceState(null, '', tab === 'online' ? '#online' : location.pathname + location.search);
                    },
                    onlineFor(r) {
                        return this.online.find((v) => v.recordingId === r.id) || null;
                    },
                    canPut(r) {
                        return !!Online && this.fileState(r) === 'found' && !this.onlineFor(r) && !!Files().file(r.id);
                    },
                    // Make smaller: the video converter, with this recording's file
                    canShrink(r) {
                        return !!r.convert && this.fileState(r) === 'found';
                    },
                    async putOnline(r) {
                        const file = Files().file(r.id);
                        if (!file || this.sending[r.id] !== undefined) return;
                        this.notice = '';
                        this.sending[r.id] = 0;
                        try {
                            const video = await Online.put(file, this.put, {
                                name: file.name, source: 'record', meta: { recordingId: r.id }, onProgress: (p) => (this.sending[r.id] = p),
                            });
                            this.online.unshift(video);
                            window.Meetly.toast('“' + r.title + '” is online. Copy its link from Online.');
                        } catch (e) {
                            if (e.full) this.notice = e.message;
                            else window.Meetly.toast(e.message, 'error');
                        } finally {
                            delete this.sending[r.id];
                        }
                    },
                    play(v) {
                        this.stop();
                        this.playing = v;
                    },
                    stop() {
                        if (this.playing && this.playing.local) URL.revokeObjectURL(this.playing.fileUrl);
                        this.playing = null;
                    },
                    /** Take a picture: the moment the video shows, saved on this computer (meet-snap.js). */
                    snap(video) {
                        if (!video || !this.playing || !window.MeetlySnap) return;
                        window.MeetlySnap.take(video, { name: String(this.playing.name).replace(/\.(mp4|m4v|mov|webm|mkv)$/i, '') + ' at ' + window.MeetlySnap.clock(video.currentTime), stamp: false, flash: video })
                            .catch((e) => window.Meetly.toast(e.message, 'error'));
                    },
                    copyLink(v) {
                        window.Meetly.copy(v.watchUrl, 'Link copied');
                    },
                    openEmbed(v) {
                        this.embedding = v;
                        if (v.width && v.height) {
                            this.embedW = 640;
                            this.embedH = Math.round(640 * v.height / v.width);
                        }
                    },
                    embedCode() {
                        return this.embedding ? Online.embed(this.embedding, this.embedSize === 'fixed' ? { width: this.embedW, height: this.embedH } : 'responsive') : '';
                    },
                    copyEmbed() {
                        window.Meetly.copy(this.embedCode(), 'Embed code copied');
                    },
                    async removeOnline(v) {
                        const yes = await window.Meetly.confirm({ title: 'Delete “' + v.name + '”?', body: 'Its link and the players on other websites stop working, and its ' + v.sizeLabel + ' of storage is free again. The file on your computer stays.', ok: 'Delete', danger: true });
                        if (!yes) return;
                        this.removing = v.id;
                        try {
                            const message = await Online.remove(v, this.put);
                            this.online = this.online.filter((x) => x.id !== v.id);
                            window.Meetly.toast(message);
                        } catch (e) {
                            window.Meetly.toast(e.message, 'error');
                        }
                        this.removing = null;
                    },
                };
                function Files() {
                    return window.MeetlyRecFiles || { file: () => null };
                }
            };
        </script>
        <script>
            /**
             * The recordings list: search (title, meeting, date), sort, grid / list
             * (remembered in this browser), and a refresh every 8 s while a
             * recording is still being made or saved.
             *
             * Each recording saved on a computer is looked for on this one
             * (meet-rec-files.js; Chrome and Edge): found, it shows a picture
             * of it and Play (it plays in this browser, nothing is uploaded);
             * not found, a warning in its place and Find it; while the
             * browser waits for the person's OK to look in the folder, a note
             * with Allow. Looked for again when the page comes back into view.
             */
            window.recordingLibrary = function (config) {
                const Files = window.MeetlyRecFiles;
                return {
                    ...window.onlineVideos(config),
                    ...Meetly.pages(24),
                    rows: config.rows || [],
                    q: '',
                    sort: 'new',
                    view: localStorage.getItem('meetly.recordings.view') === 'list' ? 'list' : 'grid',
                    timer: null,
                    canLook: !!(Files && Files.supported),
                    files: {}, // id → {state: checking | found | missing | permission, name, folder, known, thumb: url, '' (none) or null (being made)}
                    asking: [],
                    looking: false,
                    lookAgain: false,
                    start() {
                        this.tab = location.hash === '#online' ? 'online' : 'computer';
                        // a new search or order starts again at the first page
                        this.$watch('q', () => this.firstPage());
                        this.$watch('sort', () => this.firstPage());
                        this.$watch('qOnline', () => this.firstPage('online'));
                        this.poll();
                        this.checkFiles();
                        document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && this.checkFiles(true));
                    },
                    fileOf(r) {
                        return r.status === 'local' ? this.files[r.id] || null : null;
                    },
                    fileState(r) {
                        if (r.status !== 'local') return '';
                        if (!this.canLook) return 'unchecked';
                        const f = this.fileOf(r);
                        return f ? f.state : 'checking';
                    },
                    pic(r) {
                        const f = this.fileOf(r);
                        return f && f.state !== 'missing' && f.thumb ? f.thumb : '';
                    },
                    lost(r) {
                        return this.fileState(r) === 'missing';
                    },
                    busy(r) {
                        const s = this.fileState(r), f = this.fileOf(r);
                        return s === 'checking' || (s === 'found' && f.thumb === null);
                    },
                    placeholder(r) {
                        return { unchecked: 'Preview in Chrome or Edge, on a computer', checking: 'Looking for it…', permission: 'Waiting for your OK' }[this.fileState(r)] || '';
                    },
                    fileLine(r) {
                        const s = this.fileState(r), f = this.fileOf(r);
                        if (s === 'unchecked') return 'Saved on the computer that recorded it.';
                        if (s === 'checking') return 'Looking for it on this computer…';
                        if (s === 'found') return (f.folder ? f.folder + ' › ' : '') + f.name;
                        if (s === 'permission') return 'Press Allow above to look for it on this computer.';
                        if (s === 'missing') {
                            if (f.known) return 'It was moved, renamed or deleted' + (f.folder ? ' from “' + f.folder + '”' : '') + '. Find it to show it again.';
                            return (f.folder ? 'Not in “' + f.folder + '”. ' : '') + 'It may be on the computer that recorded it, or moved.';
                        }
                        return '';
                    },
                    /** Looks for the files of the recordings saved on a computer (again: all of them, else the ones not looked for yet), then makes their pictures, in the order they show. */
                    async checkFiles(again) {
                        if (!this.canLook) return;
                        if (this.looking) {
                            this.lookAgain = true;
                            return;
                        }
                        const rows = this.rows.filter((r) => r.status === 'local' && (again || !this.files[r.id]));
                        if (!rows.length) return;
                        this.looking = true;
                        try {
                            await Files.check(rows, this.files, { order: this.shown, asking: (list) => (this.asking = list) });
                        } finally {
                            this.looking = false;
                            if (this.lookAgain) {
                                this.lookAgain = false;
                                this.checkFiles(true);
                            }
                        }
                    },
                    /** Allow: the browser asks the person, then everything is looked for again. */
                    async allowFiles() {
                        await Files.allow();
                        this.checkFiles(true);
                    },
                    /** Plays here: its file found on this computer, or else its copy online. */
                    canPlay(r) {
                        return (this.fileState(r) === 'found' && !!Files.file(r.id)) || !!(this.onlineFor(r) && this.onlineFor(r).fileUrl);
                    },
                    playRec(r) {
                        const file = this.fileState(r) === 'found' ? Files.file(r.id) : null;
                        const copy = this.onlineFor(r);
                        if (file) {
                            this.play({ name: r.title, file: file.name, fileUrl: URL.createObjectURL(file), thumb: this.pic(r), local: true });
                        } else if (copy && copy.fileUrl) {
                            this.play(Object.assign({}, copy, { name: r.title }));
                        }
                    },
                    /** Find it: the person shows where the file is; it is kept for this recording (the editor opens it too). */
                    async findFile(r) {
                        try {
                            const name = await Files.pick(r, this.files);
                            if (!name) return;
                            this.asking = await Files.asking();
                            window.Meetly.toast('Found: ' + name);
                        } catch (e) {
                            window.Meetly.toast(e.message, 'error');
                        }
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
                    cloudLabel(c) {
                        if (!c) return '';
                        return { saved: 'In your ' + c.name, uploading: 'Being sent to ' + c.name, failed: 'Not in your ' + c.name + ' yet' }[c.status] || '';
                    },
                    cloudClass(c) {
                        return { saved: 'text-emerald-700', uploading: 'text-amber-700', failed: 'text-red-700' }[(c && c.status) || ''] || 'text-ink-500';
                    },
                    badgeLabel(r) {
                        const s = this.fileState(r);
                        if (s === 'found') return 'On this computer';
                        if (s === 'missing') return 'Not found';
                        return { recording: 'Recording', saving: 'Saving', local: 'On your computer', failed: 'Failed', uploaded: 'Uploaded before' }[r.status] || r.status;
                    },
                    badgeClass(r) {
                        if (this.lost(r)) return 'bg-amber-100 text-amber-900';
                        return {
                            recording: 'bg-red-600 text-white',
                            saving: 'bg-amber-100 text-amber-800',
                            local: 'bg-ink-900/80 text-white backdrop-blur-sm',
                            failed: 'bg-red-600 text-white',
                        }[r.status] || 'bg-ink-100 text-ink-700';
                    },
                    poll() {
                        clearTimeout(this.timer);
                        if (!this.rows.some((r) => r.status === 'recording' || r.status === 'saving' || (r.cloud && r.cloud.status === 'uploading'))) return;
                        this.timer = setTimeout(async () => {
                            try {
                                const res = await window.Meetly.api('GET', config.list);
                                this.rows = res.data.rows;
                                this.checkFiles();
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
