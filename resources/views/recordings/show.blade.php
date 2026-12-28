{{--
    One recording (RecordingController@show): what it is and where it is.
    Recordings are saved on the host's computer, in the folder chosen there,
    and never uploaded. The page plays the file from this computer: found in
    its folder (meet-rec-files.js, Chrome and Edge; the browser may ask first),
    or chosen here (any browser); either way it plays in the browser and
    nothing is uploaded. Take a picture saves the moment it shows (meet-snap.js). It says where the file is, renames or deletes the
    entry, and refreshes from recordings.data every 8 seconds while the
    meeting is still being recorded or saved. One uploaded
    before recordings stayed on the computer can be downloaded while its file
    is still in the library. With a Google Drive or Dropbox connected, it shows
    the copy there, or sends one: the host picks the file on their computer and
    the browser sends it straight there (public/meet-app/js/meet-cloud.js).
    Edit video opens the video editor (VideoEditorController), which works on
    the file on this computer; it needs a computer, so phones don't get it.
    Put online (when its file is found on this computer, meet-rec-files.js)
    uploads it into the library and gives it a link anyone can watch it at
    (meet-online.js); its copy online is then linked here.
--}}
<x-layouts.app :title="$rec->title ?: 'Recording'">
    <a href="{{ route('recordings.index') }}" class="mb-4 inline-flex items-center gap-1.5 text-sm font-semibold text-ink-500 hover:text-ink-900"><x-lucide-arrow-left class="size-4" /> All recordings</a>

    <section x-data="recordingPage(@js($config))" x-init="start()" class="card max-w-3xl p-5 sm:p-7" aria-labelledby="recTitle">
        <div class="flex items-start gap-4">
            <span class="hidden size-14 shrink-0 place-items-center rounded-2xl bg-gradient-to-br from-brand-500 to-brand-700 text-white shadow-glow sm:grid"><x-lucide-clapperboard class="size-6" /></span>
            <div class="min-w-0 flex-1">
                {{-- Title, renamed in place --}}
                <div x-show="!renaming" class="flex items-start gap-2">
                    <h1 id="recTitle" class="min-w-0 flex-1 text-xl font-extrabold tracking-tight break-words text-ink-900 sm:text-2xl" x-text="rec.title">{{ $config['title'] }}</h1>
                    <button type="button" class="btn btn-ghost btn-sm shrink-0" x-on:click="startRename()"><x-lucide-pencil class="size-4" /><span class="hidden sm:inline">Rename</span></button>
                </div>
                <form x-show="renaming" x-cloak class="flex flex-col gap-2 sm:flex-row" x-on:submit.prevent="rename()">
                    <label for="recName" class="sr-only">Title</label>
                    <input id="recName" x-ref="name" x-model="name" maxlength="150" class="field flex-1" x-on:keydown.escape.prevent="renaming = false">
                    <div class="flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm" :disabled="busy">Save</button>
                        <button type="button" class="btn btn-light btn-sm" x-on:click="renaming = false">Cancel</button>
                    </div>
                </form>

                <p class="mt-1 text-sm text-ink-500">
                    <span x-text="rec.room ? rec.room.title : 'Meeting'"></span><template x-if="rec.date"><span> · <span x-text="rec.date"></span></span></template><template x-if="rec.duration"><span> · <span x-text="rec.duration"></span></span></template><template x-if="rec.width && rec.height"><span> · <span x-text="rec.width + '×' + rec.height"></span></span></template>
                </p>
            </div>
        </div>

        {{-- Play it: its file on this computer (found in its folder, or chosen here), never uploaded --}}
        <div x-show="rec.state === 'local'" class="mt-6" data-rec-player>
            <div class="relative overflow-hidden rounded-2xl bg-gradient-to-br from-ink-800 to-brand-950">
                <template x-if="videoUrl">
                    <video x-ref="video" :src="videoUrl" :poster="poster || ''" controls playsinline preload="metadata" crossorigin="anonymous" class="block aspect-video w-full bg-black" data-rec-video></video>
                </template>
                <div x-show="!videoUrl" class="relative grid aspect-video place-items-center px-6 text-center text-white">
                    <img x-show="poster" :src="poster || ''" alt="" class="absolute inset-0 size-full object-cover opacity-35">
                    <div class="relative flex max-w-md flex-col items-center gap-3">
                        <template x-if="where.state === 'checking'">
                            <p class="flex items-center gap-2 text-sm text-white/80"><x-lucide-loader-circle class="size-4 animate-spin" /> Looking for it on this computer…</p>
                        </template>
                        <template x-if="where.state === 'permission'">
                            <div class="flex flex-col items-center gap-3">
                                <p class="text-sm text-white/85">Your browser needs your OK before LemonJuice can open “<span x-text="where.folder"></span>” on this computer. Nothing is uploaded.</p>
                                <button type="button" class="btn btn-primary" x-on:click="allow()" data-rec-allow><x-lucide-play class="size-4" /> Allow and play</button>
                            </div>
                        </template>
                        <template x-if="where.state === 'missing' || where.state === 'unsupported'">
                            <div class="flex flex-col items-center gap-3">
                                <p class="text-sm text-white/85" x-text="missingText()"></p>
                                <button type="button" class="btn btn-primary" x-on:click="choose()" data-rec-choose><x-lucide-folder-open class="size-4" /> Choose the file</button>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
            <div x-show="videoUrl" x-cloak class="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <p x-show="!fromOnline" class="text-xs text-ink-500">Playing <span x-text="where.name ? '“' + where.name + '”' : 'the file'"></span> from this computer. Nothing is uploaded.</p>
                <p x-show="fromOnline" class="text-xs text-ink-500">Playing its copy online: its file isn’t on this computer. <button type="button" class="font-semibold text-brand-700 hover:underline" x-on:click="choose()">Play the file on this computer</button></p>
                <button type="button" class="btn btn-light btn-sm" x-on:click="snap()" title="Save the picture the video shows now" data-rec-snap><x-lucide-camera class="size-4" /> Take a picture</button>
            </div>
            <input type="file" x-ref="pickVideo" class="sr-only" accept="video/*,.mp4,.m4v,.mov,.webm,.mkv" x-on:change="useChosen($event.target.files[0]); $event.target.value = ''" tabindex="-1" aria-hidden="true">
        </div>

        {{-- Where it is --}}
        <div class="mt-6 rounded-2xl p-4 text-sm ring-1" :class="tone()">
            <template x-if="rec.state === 'recording'">
                <p class="flex items-start gap-2"><span class="live-dot mt-1.5"></span><span><strong>Recording now.</strong> This meeting is being recorded on the host’s computer.</span></p>
            </template>
            <template x-if="rec.state === 'saving'">
                <p class="flex items-start gap-2"><x-lucide-loader-circle class="mt-0.5 size-4 shrink-0 animate-spin" /><span><strong>Saving.</strong> The recording is being saved on the host’s computer. Keep that tab open until it finishes.</span></p>
            </template>
            <template x-if="rec.state === 'local'">
                <p class="flex items-start gap-2"><x-lucide-hard-drive class="mt-0.5 size-4 shrink-0" /><span><strong>Saved on your computer.</strong> This recording is an MP4 file on the computer that recorded it, in the folder chosen there. LemonJuice does not keep a copy. <span x-text="rec.error || ''"></span></span></p>
            </template>
            <template x-if="rec.state === 'failed'">
                <p class="flex items-start gap-2"><x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" /><span><strong>This recording did not finish saving.</strong> <span x-text="rec.error || ''"></span></span></p>
            </template>
            <template x-if="rec.state === 'uploaded'">
                <p class="flex items-start gap-2"><x-lucide-info class="mt-0.5 size-4 shrink-0" />
                    <span x-show="rec.download"><strong>Uploaded before recordings stayed on your computer.</strong> Its video is still in your LemonJuice storage: download it to keep it.</span>
                    <span x-show="!rec.download"><strong>Uploaded before recordings stayed on your computer.</strong> LemonJuice no longer has its video.</span>
                </p>
            </template>
        </div>

        {{-- Its copy in the host's Google Drive or Dropbox --}}
        <div class="mt-4 rounded-2xl p-4 text-sm ring-1 ring-ink-100" x-show="drive || rec.cloud || offered" x-cloak data-cloud-box>
            <template x-if="sending">
                <div>
                    <p class="flex items-center gap-2"><x-lucide-loader-circle class="size-4 shrink-0 animate-spin" /><span>Sending to <span x-text="drive.name"></span>… <b x-text="Math.round(progress * 100) + '%'"></b> Keep this page open.</span></p>
                    <div class="mt-2 h-2 rounded-full bg-ink-100"><div class="h-2 rounded-full bg-brand-500 transition-all" :style="'width:' + Math.max(2, Math.round(progress * 100)) + '%'"></div></div>
                </div>
            </template>
            <template x-if="!sending && rec.cloud && rec.cloud.status === 'saved'">
                <p class="flex items-start gap-2 text-emerald-800"><x-lucide-cloud-check class="mt-0.5 size-4 shrink-0" /><span><strong>Saved to <span x-text="rec.cloud.name"></span></strong><span x-show="rec.cloud.file"> as “<span x-text="rec.cloud.file"></span>”</span><span x-show="rec.cloud.savedAt">, <span x-text="rec.cloud.savedAt"></span></span>. <a x-show="rec.cloud.url" :href="rec.cloud.url" target="_blank" rel="noopener" class="font-semibold text-brand-700 hover:underline">Open it</a></span></p>
            </template>
            <template x-if="!sending && rec.cloud && rec.cloud.status === 'uploading'">
                <p class="flex items-start gap-2"><x-lucide-cloud-upload class="mt-0.5 size-4 shrink-0" /><span><strong>Being sent to <span x-text="rec.cloud.name"></span></strong> from the meeting’s tab. If that tab was closed before it finished, send it again here.</span></p>
            </template>
            <template x-if="!sending && rec.cloud && rec.cloud.status === 'failed'">
                <p class="flex items-start gap-2 text-red-800"><x-lucide-cloud-alert class="mt-0.5 size-4 shrink-0" /><span><strong>Not saved to <span x-text="rec.cloud.name"></span>.</strong> <span x-text="rec.cloud.error || ''"></span></span></p>
            </template>
            <template x-if="!sending && !rec.cloud && drive">
                <p class="flex items-start gap-2"><x-lucide-cloud-upload class="mt-0.5 size-4 shrink-0" /><span>Not in your <span x-text="drive.name"></span> yet.</span></p>
            </template>
            <template x-if="!drive && offered && !(rec.cloud && rec.cloud.status === 'saved')">
                <p class="flex items-start gap-2"><x-lucide-cloud-upload class="mt-0.5 size-4 shrink-0" /><span>Keep your recordings in your Google Drive or Dropbox too. <a :href="settingsUrl" class="font-semibold text-brand-700 hover:underline">Connect one</a></span></p>
            </template>
            <template x-if="drive && !sending && !(rec.cloud && rec.cloud.status === 'saved')">
                <div class="mt-3">
                    <button type="button" class="btn btn-primary btn-sm" x-on:click="$refs.file.click()" data-cloud-send><x-lucide-cloud-upload class="size-4" /> <span x-text="(rec.cloud ? 'Send again to ' : 'Send to ') + drive.name"></span></button>
                    <p class="mt-2 text-xs text-ink-500">You pick the video on this computer<span x-show="rec.cloud && rec.cloud.file">: “<span x-text="rec.cloud && rec.cloud.file"></span>”</span>, in the folder you chose when you recorded. It goes straight to your <span x-text="drive.name"></span>, not through LemonJuice.</p>
                </div>
            </template>
            <input type="file" x-ref="file" class="sr-only" accept="video/mp4,video/webm,.mp4,.webm" x-on:change="send($event.target.files[0]); $event.target.value = ''" tabindex="-1" aria-hidden="true">
        </div>

        {{-- Online: its copy anyone with the link can watch, or Put online while its file is on this computer --}}
        <div class="mt-4 rounded-2xl p-4 text-sm ring-1 ring-ink-100" x-show="online || found || putting !== null" x-cloak data-online-box>
            <template x-if="online">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <p class="flex min-w-0 flex-1 items-start gap-2 text-emerald-800"><x-lucide-globe class="mt-0.5 size-4 shrink-0" /><span class="min-w-0"><strong>Online.</strong> Anyone with the link can watch it: <a :href="online.watchUrl" target="_blank" rel="noopener" class="font-semibold break-all text-brand-700 hover:underline" x-text="online.watchUrl"></a></span></p>
                    <div class="flex shrink-0 gap-2">
                        <button type="button" class="btn btn-light btn-sm" x-on:click="window.Meetly.copy(online.watchUrl, 'Link copied')"><x-lucide-link class="size-4" /> Copy link</button>
                        <a href="{{ route('recordings.index') }}#online" class="btn btn-light btn-sm"><x-lucide-code class="size-4" /> Embed</a>
                    </div>
                </div>
            </template>
            <template x-if="!online && putting !== null">
                <div>
                    <p class="flex items-center gap-2"><x-lucide-loader-circle class="size-4 shrink-0 animate-spin" /><span>Putting it online… <b x-text="Math.round(putting * 100) + '%'"></b> Keep this page open.</span></p>
                    <div class="mt-2 h-2 rounded-full bg-ink-100"><div class="h-2 rounded-full bg-brand-500 transition-all" :style="'width:' + Math.max(2, Math.round(putting * 100)) + '%'"></div></div>
                </div>
            </template>
            <template x-if="!online && putting === null && found">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <p class="flex flex-1 items-start gap-2"><x-lucide-globe class="mt-0.5 size-4 shrink-0" /><span>Share it with a link anyone can watch, or show it on your website. It is uploaded to your LemonJuice storage (<span x-text="window.MeetlyOnline.bytes(put.cap - put.used)"></span> left).</span></p>
                    <button type="button" class="btn btn-primary btn-sm shrink-0" x-on:click="putOnline()" data-put-online><x-lucide-globe class="size-4" /> Put online</button>
                </div>
            </template>
            <p x-show="full" class="mt-3 text-amber-900"><span x-text="full"></span> <a :href="put.storageUrl" class="font-semibold underline">Add more storage under Billing</a></p>
        </div>

        <div class="mt-6 flex flex-wrap gap-2">
            <template x-if="rec.state === 'local'">
                <button type="button" class="btn btn-primary btn-sm" x-on:click="play()" data-rec-play><x-lucide-play class="size-4" /> Play</button>
            </template>
            <template x-if="rec.state === 'local'">
                <a :href="rec.routes.edit" class="btn btn-light btn-sm hidden sm:inline-flex" data-edit-video><x-lucide-scissors class="size-4" /> Edit video</a>
            </template>
            <template x-if="rec.state === 'local'">
                <a :href="rec.routes.convert" class="btn btn-light btn-sm" title="Make a smaller copy, or save it in another format (the video converter)" data-make-smaller><x-lucide-shrink class="size-4" /> Make smaller</a>
            </template>
            <template x-if="rec.download">
                <a :href="rec.download.url" class="btn btn-primary btn-sm"><x-lucide-download class="size-4" /> Download <span class="font-normal opacity-80" x-text="'(' + rec.download.size + ')'"></span></a>
            </template>
            <template x-if="rec.room && rec.room.url">
                <a :href="rec.room.url" class="btn btn-light btn-sm"><x-lucide-video class="size-4" /> Open the meeting room</a>
            </template>
            <button type="button" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700" x-on:click="remove()" :disabled="busy"><x-lucide-trash-2 class="size-4" /> Delete</button>
        </div>
        <p class="mt-3 text-xs text-ink-500">Deleting takes it off this list. A file saved on a computer stays there.</p>
    </section>

    <x-slot:scripts>
        <script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-cloud.js') }}"></script>
        <script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-rec-files.js') }}"></script>
        <script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-snap.js') }}"></script>
        <script src="{{ \App\Services\Media\MediaStorage::versioned('studio-app/js/studio-core.js') }}"></script>
        <script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-online.js') }}"></script>
        <script>
            /**
             * The recording page: plays its file from this computer, rename in place, delete, send it to the
             * connected Google Drive or Dropbox, and a refresh every 8 s while it is still recording, saving or
             * being sent from the meeting's tab.
             */
            window.recordingPage = function (config) {
                return {
                    rec: config,
                    drive: config.drive,
                    offered: config.cloudOffered,
                    settingsUrl: config.cloudSettingsUrl,
                    name: config.title,
                    renaming: false,
                    busy: false,
                    sending: false,
                    progress: 0,
                    timer: null,
                    // Put online: its copy online (null: none), its file found on this computer, the upload's progress
                    online: config.online,
                    put: config.putOnline,
                    found: false,
                    putting: null,
                    full: '',
                    // Play: where its file is (state: checking | found | permission | missing | unsupported; name, folder,
                    // known), the File (found or chosen), what the player plays, and the picture kept from the list
                    where: { state: 'checking' },
                    localFile: null,
                    videoUrl: null,
                    fromOnline: false,
                    poster: null,
                    start() {
                        window.addEventListener('beforeunload', (e) => {
                            if (!this.sending && this.putting === null) return;
                            e.preventDefault();
                            e.returnValue = 'The recording is still being sent.';
                        });
                        this.poll();
                        this.look();
                    },
                    row() {
                        return { id: config.id, title: config.title, status: 'local', ts: config.ts, durationMs: config.durationMs };
                    },
                    /** Is its file on this computer (Chrome and Edge): then it plays here, and can be put online from here. */
                    async look() {
                        const Files = window.MeetlyRecFiles;
                        if (config.state !== 'local') return;
                        if (!Files || !Files.supported) {
                            this.where = { state: 'unsupported' };
                            this.orOnline();
                            return;
                        }
                        let got = new Map();
                        try {
                            // lookAll, not check: check also draws a picture (the list's is shown, kept from there)
                            got = await Files.lookAll([this.row()]);
                        } catch (e) {
                            // not found, as below
                        }
                        this.where = got.get(config.id) || { state: 'missing', known: false };
                        if (this.where.state === 'permission') await Files.asking();
                        this.poster = this.poster || (await Files.kept(config.id).catch(() => null));
                        this.use(Files.file(config.id));
                        this.orOnline();
                    },
                    /** Not on this computer but put online: its copy online plays (in any browser). */
                    orOnline() {
                        if (this.videoUrl || !this.online || !this.online.fileUrl) return;
                        this.videoUrl = this.online.fileUrl;
                        this.fromOnline = true;
                        this.poster = this.poster || this.online.thumb || null;
                    },
                    /** The player gets the file (read in this browser, never uploaded); Put online uploads the same one. */
                    use(file) {
                        if (!file) return;
                        if (this.videoUrl && !this.fromOnline) URL.revokeObjectURL(this.videoUrl);
                        this.localFile = file;
                        this.videoUrl = URL.createObjectURL(file);
                        this.fromOnline = false;
                        this.found = !!window.MeetlyOnline;
                    },
                    missingText() {
                        const w = this.where;
                        if (w.state === 'unsupported') return 'Choose its video file on this computer to play it here.';
                        if (w.known) return 'Its file was moved, renamed or deleted' + (w.folder ? ' from “' + w.folder + '”' : '') + '. Choose it to play it here.';
                        return (w.folder ? 'It isn’t in “' + w.folder + '” on this computer. ' : 'It is saved on the computer that recorded it. ') + 'Choose its file to play it here.';
                    },
                    /** Play: the player, or first the browser's OK to open its folder, or the file window. */
                    play() {
                        if (this.videoUrl) return this.startPlaying();
                        if (this.where.state === 'permission') return this.allow();
                        if (this.where.state !== 'checking') this.choose();
                    },
                    /** Take a picture: the moment the video shows, saved on this computer (meet-snap.js). */
                    snap() {
                        const v = this.$refs.video;
                        if (!v || !window.MeetlySnap) return;
                        window.MeetlySnap.take(v, { name: config.title + ' at ' + window.MeetlySnap.clock(v.currentTime), stamp: false, flash: v })
                            .catch((e) => window.Meetly.toast(e.message, 'error'));
                    },
                    startPlaying() {
                        this.$nextTick(() => {
                            const v = this.$refs.video;
                            if (!v) return;
                            v.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                            v.play().catch(() => { /* the person presses play */ });
                        });
                    },
                    async allow() {
                        if (await window.MeetlyRecFiles.allow()) await this.look();
                        if (this.videoUrl) this.startPlaying();
                    },
                    /** The file window. In Chrome and Edge the file is kept for this recording (found by itself next time; the editor opens it too). */
                    async choose() {
                        const Files = window.MeetlyRecFiles;
                        if (!Files || !Files.supported || typeof window.showOpenFilePicker !== 'function') {
                            this.$refs.pickVideo.click();
                            return;
                        }
                        try {
                            const got = await Files.find(this.row());
                            if (!got) return;
                            this.where = got;
                            this.use(Files.file(config.id));
                            this.startPlaying();
                        } catch (e) {
                            window.Meetly.toast(e.message, 'error');
                        }
                    },
                    useChosen(file) {
                        if (!file) return;
                        this.where = { state: 'found', name: file.name };
                        this.use(file);
                        this.startPlaying();
                    },
                    async putOnline() {
                        const file = this.localFile;
                        if (!file || this.putting !== null) return;
                        this.full = '';
                        this.putting = 0;
                        try {
                            this.online = await window.MeetlyOnline.put(file, this.put, {
                                name: file.name, source: 'record', meta: { recordingId: config.id }, onProgress: (p) => (this.putting = p),
                            });
                            window.Meetly.toast('It’s online. Copy its link to share it.');
                        } catch (e) {
                            if (e.full) this.full = e.message;
                            else window.Meetly.toast(e.message, 'error');
                        }
                        this.putting = null;
                    },
                    async send(file) {
                        if (!file || this.sending) return;
                        this.sending = true;
                        this.progress = 0;
                        try {
                            this.rec.cloud = await window.MeetlyCloud.send(file, {
                                url: this.rec.routes.cloud,
                                api: (url, body) => window.Meetly.api('POST', url, body).then((r) => r.data),
                                name: file.name,
                                onProgress: (p) => (this.progress = p),
                            });
                            window.Meetly.toast('Saved to ' + this.drive.name);
                        } catch (e) {
                            window.Meetly.toast(e.message, 'error');
                            this.refresh();
                        }
                        this.sending = false;
                    },
                    async refresh() {
                        try {
                            const res = await window.Meetly.api('GET', this.rec.routes.data);
                            this.rec = Object.assign({}, res.data, { title: this.renaming ? this.rec.title : res.data.title });
                        } catch (e) {
                            /* the page still shows the last state */
                        }
                    },
                    tone() {
                        return {
                            recording: 'bg-accent-50 text-accent-800 ring-accent-100',
                            saving: 'bg-amber-50 text-amber-900 ring-amber-200',
                            failed: 'bg-red-50 text-red-800 ring-red-100',
                        }[this.rec.state] || 'bg-ink-50 text-ink-700 ring-ink-100';
                    },
                    startRename() {
                        this.name = this.rec.title;
                        this.renaming = true;
                        this.$nextTick(() => this.$refs.name.select());
                    },
                    async rename() {
                        this.busy = true;
                        try {
                            const res = await window.Meetly.api('POST', this.rec.routes.action, { action: 'rename', title: this.name });
                            this.rec.title = res.data.title;
                            this.renaming = false;
                            window.Meetly.toast('Renamed');
                        } catch (e) {
                            window.Meetly.toast(e.message, 'error');
                        }
                        this.busy = false;
                    },
                    async remove() {
                        const yes = await window.Meetly.confirm({ title: 'Delete this recording?', body: 'It comes off your Recordings list. A file saved on a computer stays there.', ok: 'Delete', danger: true });
                        if (!yes) return;
                        this.busy = true;
                        try {
                            const res = await window.Meetly.api('POST', this.rec.routes.action, { action: 'delete' });
                            window.location.href = res.data.redirect;
                        } catch (e) {
                            window.Meetly.toast(e.message, 'error');
                            this.busy = false;
                        }
                    },
                    poll() {
                        clearTimeout(this.timer);
                        const elsewhere = this.rec.cloud && this.rec.cloud.status === 'uploading' && !this.sending;
                        if (this.rec.state !== 'recording' && this.rec.state !== 'saving' && !elsewhere) return;
                        this.timer = setTimeout(async () => {
                            if (!this.sending) await this.refresh();
                            this.poll();
                        }, 8000);
                    },
                };
            };
        </script>
    </x-slot:scripts>
</x-layouts.app>
