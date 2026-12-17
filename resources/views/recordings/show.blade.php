{{--
    One recording (RecordingController@show): what it is and where it is.
    Recordings are saved on the host's computer, in the folder chosen there,
    and never uploaded, so this page has no player: it says where the file is,
    renames or deletes the entry, and refreshes from recordings.data every 8
    seconds while the meeting is still being recorded or saved. One uploaded
    before recordings stayed on the computer can be downloaded while its file
    is still in the library.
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

        {{-- Where it is --}}
        <div class="mt-6 rounded-2xl p-4 text-sm ring-1" :class="tone()">
            <template x-if="rec.state === 'recording'">
                <p class="flex items-start gap-2"><span class="live-dot mt-1.5"></span><span><strong>Recording now.</strong> This meeting is being recorded on the host’s computer.</span></p>
            </template>
            <template x-if="rec.state === 'saving'">
                <p class="flex items-start gap-2"><x-lucide-loader-circle class="mt-0.5 size-4 shrink-0 animate-spin" /><span><strong>Saving.</strong> The recording is being saved on the host’s computer. Keep that tab open until it finishes.</span></p>
            </template>
            <template x-if="rec.state === 'local'">
                <p class="flex items-start gap-2"><x-lucide-hard-drive class="mt-0.5 size-4 shrink-0" /><span><strong>Saved on your computer.</strong> This recording is an MP4 file on the computer that recorded it, in the folder chosen there. Meetly does not keep a copy. <span x-text="rec.error || ''"></span></span></p>
            </template>
            <template x-if="rec.state === 'failed'">
                <p class="flex items-start gap-2"><x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" /><span><strong>This recording did not finish saving.</strong> <span x-text="rec.error || ''"></span></span></p>
            </template>
            <template x-if="rec.state === 'uploaded'">
                <p class="flex items-start gap-2"><x-lucide-info class="mt-0.5 size-4 shrink-0" />
                    <span x-show="rec.download"><strong>Uploaded before recordings stayed on your computer.</strong> Its video is still in your Meetly storage: download it to keep it.</span>
                    <span x-show="!rec.download"><strong>Uploaded before recordings stayed on your computer.</strong> Meetly no longer has its video.</span>
                </p>
            </template>
        </div>

        <div class="mt-6 flex flex-wrap gap-2">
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
        <script>
            /** The recording page: rename in place, delete, and a refresh every 8 s while it is still recording or saving. */
            window.recordingPage = function (config) {
                return {
                    rec: config,
                    name: config.title,
                    renaming: false,
                    busy: false,
                    timer: null,
                    start() {
                        this.poll();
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
                        if (this.rec.state !== 'recording' && this.rec.state !== 'saving') return;
                        this.timer = setTimeout(async () => {
                            try {
                                const res = await window.Meetly.api('GET', this.rec.routes.data);
                                this.rec = Object.assign({}, res.data, { title: this.renaming ? this.rec.title : res.data.title });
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
