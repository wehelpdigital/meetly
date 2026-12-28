{{--
    The video converter (VideoConverterController, /converter), on every plan: videos and sound files are made
    smaller or changed to another format in this browser by public/studio-app/js/studio-convert.js (Mediabunny,
    WebCodecs). Files are read on the computer and the new ones are written into a folder the person picks
    (Chrome and Edge) or downloaded. Nothing is uploaded.

    ?recording={id} (Make smaller on the Recordings page and the dashboard): that recording's file is looked for on
    this computer (meet-rec-files.js) and put in the list first.

    Every choice is a row of buttons (no dropdowns); Trim opens a window (a sheet on phones).
--}}
@php
    $v = fn (string $path) => \App\Services\Media\MediaStorage::versioned($path);
@endphp
<x-layouts.app title="Video converter" heading="Video converter" subheading="Make videos and sound files smaller, or change their format. It all happens on this computer: nothing is uploaded.">
    <x-slot:importmap>
        {{-- the AAC helper (Firefox, Safari) imports "./mediabunny.min.js": this sends it to the versioned file the converter loads, so both share one library --}}
        <script type="importmap">@json(['imports' => [asset('studio-app/vendor/mediabunny.min.js') => $config['mediabunnyUrl']]], JSON_UNESCAPED_SLASHES)</script>
    </x-slot:importmap>
    <x-slot:actions>
        <a href="{{ route('editor') }}" class="btn btn-light"><x-lucide-scissors class="size-4" /> Video editor</a>
    </x-slot:actions>

    <div x-data="videoConverter(@js($config))" x-init="start()" class="space-y-6" data-converter
        x-on:dragover.window.prevent="dragging = true" x-on:dragleave.window="if (!$event.relatedTarget) dragging = false" x-on:drop.window.prevent="dropped($event)">

        {{-- This browser can't do it --}}
        <div x-show="missing" x-cloak class="flex items-start gap-3 rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200" role="alert" data-convert-missing>
            <x-lucide-triangle-alert class="mt-0.5 size-5 shrink-0" />
            <p x-text="missing"></p>
        </div>

        {{-- Make smaller, from the Recordings page: that recording's file on this computer --}}
        <template x-if="rec">
            <div class="flex flex-wrap items-center gap-3 rounded-2xl bg-brand-50 px-4 py-3 text-sm text-ink-800 ring-1 ring-brand-100" data-convert-recording>
                <x-lucide-clapperboard class="size-5 shrink-0 text-brand-700" />
                <p class="min-w-0 flex-1">
                    <b class="text-ink-900" x-text="rec.title"></b>:
                    <span x-text="recLine()"></span>
                </p>
                <button type="button" x-show="recState === 'permission'" class="btn btn-primary btn-sm" x-on:click="allowRecording()" data-convert-allow><x-lucide-folder-open class="size-4" /> Allow</button>
                <button type="button" x-show="recState === 'missing' || recState === 'unsupported'" class="btn btn-light btn-sm" x-on:click="findRecording()" data-convert-find><x-lucide-folder-search class="size-4" /> Find it</button>
            </div>
        </template>

        <div class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_400px]">
            <div class="min-w-0 space-y-4">
                {{-- Files: drop or choose --}}
                <div class="card relative flex flex-col items-center gap-3 border-2 border-dashed p-6 text-center transition sm:p-8"
                    :class="dragging ? 'border-brand-500 bg-brand-50' : 'border-ink-200'" data-convert-drop>
                    <span class="grid size-14 place-items-center rounded-2xl bg-lemon-100 text-ink-900 ring-1 ring-lemon-300"><x-lucide-file-video class="size-7" /></span>
                    <div>
                        <p class="text-base font-bold text-ink-900">Drop videos or sound files here</p>
                        <p class="mt-1 text-sm text-ink-600">MP4, MOV, WebM, MKV, M4A, MP3, WAV and more. Several at once is fine: they are converted one after another.</p>
                    </div>
                    <button type="button" class="btn btn-primary" x-on:click="choose()" data-convert-choose><x-lucide-folder-open class="size-4" /> Choose files</button>
                </div>

                {{-- The list --}}
                <div x-show="items.length" x-cloak class="card divide-y divide-ink-100 overflow-hidden" data-convert-list>
                    <template x-for="it in items" :key="it.id">
                        <div class="p-4" :data-convert-item="it.status">
                            <div class="flex items-start gap-3">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-ink-50 text-ink-500 ring-1 ring-ink-100">
                                    <x-lucide-film x-show="!it.info || it.info.hasVideo" class="size-5" />
                                    <x-lucide-file-audio x-show="it.info && !it.info.hasVideo" x-cloak class="size-5" />
                                </span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate font-semibold text-ink-900" :title="it.name" x-text="it.name"></p>
                                    <p class="truncate text-xs text-ink-500">
                                        <span x-text="bytes(it.size)"></span>
                                        <span x-show="it.info" x-text="it.info ? ' · ' + describe(it.info) : ''"></span>
                                        <span x-show="it.status === 'reading'">· Reading it…</span>
                                        <span x-show="it.trim" x-cloak class="font-semibold text-brand-700" x-text="it.trim ? ' · Trimmed to ' + time(it.trim.start) + '–' + time(it.trim.end) : ''"></span>
                                    </p>

                                    {{-- before: about how big the new file gets --}}
                                    <template x-if="['ready', 'stopped'].includes(it.status) && planOf(it)">
                                        <div class="mt-1.5 text-sm" data-convert-estimate>
                                            <p x-show="planOf(it).error" class="font-medium text-red-700" x-text="planOf(it).error"></p>
                                            <p x-show="!planOf(it).error" class="text-ink-700">
                                                <x-lucide-arrow-right class="inline size-3.5 text-ink-400" />
                                                <b x-text="planOf(it).ext.toUpperCase()"></b>, about <b x-text="bytes(planOf(it).bytes)"></b>
                                                <span x-show="planOf(it).width" x-text="'(' + planOf(it).width + ' × ' + planOf(it).height + ')'" class="text-ink-500"></span>
                                                <span class="font-semibold" :class="planOf(it).bytes < it.size ? 'text-emerald-700' : 'text-amber-700'" x-text="'· ' + saved(it.size, planOf(it).bytes)"></span>
                                            </p>
                                            <template x-for="n in planOf(it).notes" :key="n">
                                                <p class="mt-0.5 text-xs text-ink-500" x-text="n"></p>
                                            </template>
                                        </div>
                                    </template>

                                    {{-- while it is made --}}
                                    <div x-show="it.status === 'working'" x-cloak class="mt-2" role="status">
                                        <div class="h-2 overflow-hidden rounded-full bg-ink-100"><div class="h-full rounded-full bg-brand-500 transition-[width] duration-200" :style="'width:' + Math.round(it.p * 100) + '%'"></div></div>
                                        <p class="mt-1 text-xs font-medium text-ink-600"><span x-text="Math.round(it.p * 100) + '%'"></span><span x-show="it.left" x-text="' · ' + left(it.left)"></span><span x-show="it.again" x-cloak> · It came out too big: once more, a little smaller</span></p>
                                    </div>
                                    <p x-show="it.status === 'waiting'" x-cloak class="mt-1.5 text-xs font-medium text-ink-500">Waiting for its turn…</p>

                                    {{-- after --}}
                                    <div x-show="it.status === 'done'" x-cloak class="mt-1.5 text-sm" data-convert-done>
                                        <p class="text-ink-800">
                                            <x-lucide-circle-check class="inline size-4 text-emerald-600" />
                                            <span x-text="bytes(it.size)"></span> <x-lucide-arrow-right class="inline size-3.5 text-ink-400" /> <b x-text="it.result ? bytes(it.result.bytes) : ''"></b>
                                            <span class="font-semibold" :class="it.result && it.result.bytes < it.size ? 'text-emerald-700' : 'text-amber-700'" x-text="it.result ? '· ' + saved(it.size, it.result.bytes) : ''"></span>
                                        </p>
                                        <p class="mt-0.5 truncate text-xs text-ink-500" x-text="it.result ? '“' + it.result.name + '” is in ' + (it.result.where ? 'the folder “' + it.result.where + '”' : 'your Downloads') + '.' : ''"></p>
                                        <p x-show="it.result && it.result.over" x-cloak class="mt-0.5 text-xs font-medium text-amber-700" x-text="it.result && it.result.over ? 'It is still over ' + bytes(it.result.plan.limit) + ': choose a smaller size or a smaller picture, and convert it again.' : ''"></p>
                                    </div>
                                    <p x-show="it.status === 'failed'" x-cloak class="mt-1.5 text-sm font-medium text-red-700" x-text="it.error" data-convert-error></p>
                                    <p x-show="it.status === 'stopped'" x-cloak class="mt-1 text-xs font-medium text-ink-500">Stopped. Nothing was saved.</p>
                                </div>
                                <div class="flex shrink-0 flex-wrap justify-end gap-1.5">
                                    <button type="button" x-show="it.info && ['ready', 'stopped', 'failed'].includes(it.status) && !busy" class="btn btn-light btn-sm" x-on:click="openTrim(it)" data-convert-trim><x-lucide-scissors class="size-3.5" /> Trim</button>
                                    <button type="button" x-show="it.status === 'done' && it.result && !it.result.handle" x-cloak class="btn btn-light btn-sm" x-on:click="downloadAgain(it)"><x-lucide-download class="size-3.5" /> Download</button>
                                    <button type="button" x-show="it.status === 'working'" x-cloak class="btn btn-light btn-sm" x-on:click="stop()" data-convert-stop><x-lucide-circle-x class="size-3.5" /> Cancel</button>
                                    <button type="button" x-show="it.status !== 'working' && it.status !== 'waiting'" class="rounded-lg p-1.5 text-ink-400 hover:bg-ink-100 hover:text-ink-700" x-on:click="remove(it)" :aria-label="'Take ' + it.name + ' off the list'" data-convert-remove><x-lucide-x class="size-4" /></button>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>

                <div x-show="!items.length" class="grid gap-3 sm:grid-cols-3">
                    @foreach ([['shrink', 'Smaller files', 'A two-hour recording often gets 5 to 10 times smaller, clear enough to send.'], ['arrow-right-left', 'Any format', 'MP4 for sharing, WebM for websites, MOV and MKV, or only the sound as M4A, Ogg or WAV.'], ['lock', 'Stays on your computer', 'Your files are never uploaded. Close the tab and nothing is left anywhere else.']] as [$icon, $label, $text])
                        <div class="rounded-2xl bg-white/60 p-4 ring-1 ring-ink-100">
                            <x-dynamic-component :component="'lucide-' . $icon" class="size-5 text-brand-600" />
                            <p class="mt-2 text-sm font-bold text-ink-900">{{ $label }}</p>
                            <p class="mt-1 text-xs text-ink-600">{{ $text }}</p>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- The choices --}}
            <div class="xl:sticky xl:top-24 xl:self-start">
                <x-ui.card padding="p-5" class="space-y-5">
                    <div>
                        <h2 class="text-sm font-bold text-ink-900">Save as</h2>
                        <p class="mt-2 text-xs font-semibold tracking-wide text-ink-500 uppercase">Video</p>
                        <div class="mt-1.5 grid grid-cols-2 gap-2" data-convert-formats>
                            <template x-for="k in ['mp4', 'webm', 'mov', 'mkv']" :key="k">
                                <button type="button" class="rounded-xl px-3 py-2 text-left ring-1 transition" :class="choice.format === k ? 'bg-lemon-100 ring-2 ring-lemon-500' : 'bg-white ring-ink-200 hover:ring-ink-300'" :aria-pressed="choice.format === k" x-on:click="set('format', k)" :data-format="k">
                                    <span class="block text-sm font-bold text-ink-900" x-text="formats[k].label"></span>
                                    <span class="block text-xs text-ink-500" x-text="formats[k].hint"></span>
                                </button>
                            </template>
                        </div>
                        <p class="mt-3 text-xs font-semibold tracking-wide text-ink-500 uppercase">Only the sound</p>
                        <div class="mt-1.5 grid grid-cols-3 gap-2">
                            <template x-for="k in ['m4a', 'ogg', 'wav']" :key="k">
                                <button type="button" class="rounded-xl px-3 py-2 text-left ring-1 transition" :class="choice.format === k ? 'bg-lemon-100 ring-2 ring-lemon-500' : 'bg-white ring-ink-200 hover:ring-ink-300'" :aria-pressed="choice.format === k" x-on:click="set('format', k)" :data-format="k">
                                    <span class="block text-sm font-bold text-ink-900" x-text="formats[k].label"></span>
                                    <span class="block text-xs text-ink-500" x-text="formats[k].hint"></span>
                                </button>
                            </template>
                        </div>
                    </div>

                    <div>
                        <h2 class="text-sm font-bold text-ink-900">Size and quality</h2>
                        <div class="mt-2 grid gap-2" data-convert-presets>
                            <template x-for="k in ['smallest', 'balanced', 'high', 'copy', 'fit']" :key="k">
                                <button type="button" class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-left ring-1 transition" :class="choice.preset === k ? 'bg-lemon-100 ring-2 ring-lemon-500' : 'bg-white ring-ink-200 hover:ring-ink-300'" :aria-pressed="choice.preset === k" x-on:click="set('preset', k)" :data-preset="k">
                                    <span class="grid size-4 shrink-0 place-items-center rounded-full ring-2" :class="choice.preset === k ? 'ring-brand-600' : 'ring-ink-300'"><span x-show="choice.preset === k" class="size-2 rounded-full bg-brand-600"></span></span>
                                    <span class="min-w-0">
                                        <span class="block text-sm font-bold text-ink-900" x-text="presets[k].label"></span>
                                        <span class="block text-xs text-ink-500" x-text="presets[k].hint"></span>
                                    </span>
                                </button>
                            </template>
                        </div>
                        <div x-show="choice.preset === 'fit'" x-collapse x-cloak class="mt-3" data-convert-fit>
                            <p class="text-xs font-semibold text-ink-600">Make each file at most</p>
                            <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                                <template x-for="mb in fitSizes" :key="mb">
                                    <button type="button" class="rounded-lg px-2.5 py-1.5 text-sm font-semibold ring-1 transition" :class="Number(choice.fitMb) === mb ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300'" x-on:click="set('fitMb', mb)" x-text="mb + ' MB'"></button>
                                </template>
                                <label class="flex items-center gap-1.5 text-sm text-ink-600">
                                    <input type="number" min="1" max="20000" step="1" class="field w-20 py-1.5" x-model.number="choice.fitMb" x-on:input="remember()" aria-label="Size in MB" data-convert-fit-mb> MB
                                </label>
                            </div>
                        </div>
                    </div>

                    <div>
                        <button type="button" class="flex w-full items-center justify-between text-sm font-bold text-ink-900" x-on:click="more = !more" :aria-expanded="more" data-convert-more>
                            More choices <x-lucide-chevron-down class="size-4 text-ink-500 transition" ::class="more && 'rotate-180'" />
                        </button>
                        <div x-show="more" x-collapse x-cloak class="mt-3 space-y-3">
                            <div :class="formats[choice.format].kind === 'audio' && 'pointer-events-none opacity-45'">
                                <p class="text-xs font-semibold text-ink-600">Picture size</p>
                                <div class="mt-1.5 flex flex-wrap gap-1.5" data-convert-resolutions>
                                    <template x-for="[v, l] in resolutions" :key="v">
                                        <button type="button" class="rounded-lg px-2.5 py-1.5 text-sm font-semibold ring-1 transition" :class="Number(choice.resolution) === v ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300'" x-on:click="set('resolution', v)" x-text="l" :data-resolution="v"></button>
                                    </template>
                                </div>
                            </div>
                            <div :class="formats[choice.format].kind === 'audio' && 'pointer-events-none opacity-45'">
                                <p class="text-xs font-semibold text-ink-600">Frame rate</p>
                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                    <template x-for="[v, l] in rates" :key="v">
                                        <button type="button" class="rounded-lg px-2.5 py-1.5 text-sm font-semibold ring-1 transition" :class="Number(choice.fps) === v ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300'" x-on:click="set('fps', v)" x-text="l"></button>
                                    </template>
                                </div>
                            </div>
                            <div>
                                <p class="text-xs font-semibold text-ink-600">Sound</p>
                                <div class="mt-1.5 flex flex-wrap gap-1.5" data-convert-sounds>
                                    <template x-for="[v, l] in sounds" :key="v">
                                        <button type="button" class="rounded-lg px-2.5 py-1.5 text-sm font-semibold ring-1 transition" :class="choice.sound === v ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300'" x-on:click="set('sound', v)" x-text="l" :data-sound="v"></button>
                                    </template>
                                </div>
                            </div>
                            <p class="text-xs text-ink-500">To keep only a part of a file, press <b>Trim</b> beside it.</p>
                        </div>
                    </div>

                    <div class="rounded-2xl bg-ink-50 p-3 ring-1 ring-ink-100">
                        <p class="text-xs font-semibold text-ink-600">Where the new files go</p>
                        <div class="mt-1 flex items-center gap-2 text-sm text-ink-800">
                            <x-lucide-folder class="size-4 shrink-0 text-ink-500" />
                            <span class="min-w-0 flex-1 truncate" x-text="folder ? 'The folder “' + folder.name + '”' : 'Your Downloads'" data-convert-where></span>
                            <button type="button" x-show="canFolder" class="btn btn-light btn-sm shrink-0" x-on:click="chooseFolder()" :disabled="busy" x-text="folder ? 'Another folder' : 'Choose a folder'" data-convert-folder></button>
                        </div>
                        <p class="mt-1.5 text-xs text-ink-500">Your originals stay as they are.</p>
                    </div>

                    <div>
                        <p x-show="todo().length" class="mb-2 text-sm text-ink-700" data-convert-total>
                            <span x-text="todo().length === 1 ? '1 file' : todo().length + ' files'"></span>:
                            about <b x-text="bytes(totalAfter())"></b> from <span x-text="bytes(totalBefore())"></span>
                        </p>
                        <button type="button" x-show="!busy" class="btn btn-primary w-full py-3" :disabled="!todo().length || !!missing" x-on:click="convertAll()" data-convert-go>
                            <x-lucide-wand-sparkles class="size-4" /> <span x-text="todo().length > 1 ? 'Convert ' + todo().length + ' files' : 'Convert'"></span>
                        </button>
                        <button type="button" x-show="busy" x-cloak class="btn btn-light w-full py-3" x-on:click="stop()"><x-lucide-circle-x class="size-4" /> Cancel</button>
                        <p class="mt-2 text-center text-xs text-ink-500" x-show="busy" x-cloak>Keep this tab open until it is done.</p>
                    </div>
                </x-ui.card>
            </div>
        </div>

        {{-- Trim: keep only a part of one file --}}
        <x-ui.modal name="convert-trim" title="Keep only a part" max-width="sm:max-w-2xl">
            <template x-if="trimming">
                <div class="space-y-4" data-convert-trim-window>
                    <video x-show="trimming.info.hasVideo" x-ref="trimPlayer" :src="trimming.url" controls playsinline preload="metadata" class="aspect-video w-full rounded-2xl bg-ink-950" x-on:timeupdate="trimNow = $event.target.currentTime"></video>
                    <audio x-show="!trimming.info.hasVideo" x-ref="trimSound" :src="trimming.url" controls preload="metadata" class="w-full" x-on:timeupdate="trimNow = $event.target.currentTime"></audio>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="field-label">Start</span>
                            <div class="flex gap-2">
                                <input type="text" inputmode="decimal" class="field" x-model="trimStart" placeholder="0:00" data-convert-trim-start>
                                <button type="button" class="btn btn-light btn-sm shrink-0" x-on:click="trimStart = time(trimNow, true)">Here</button>
                            </div>
                        </label>
                        <label class="block">
                            <span class="field-label">End</span>
                            <div class="flex gap-2">
                                <input type="text" inputmode="decimal" class="field" x-model="trimEnd" :placeholder="time(trimming.info.seconds)" data-convert-trim-end>
                                <button type="button" class="btn btn-light btn-sm shrink-0" x-on:click="trimEnd = time(trimNow, true)">Here</button>
                            </div>
                        </label>
                    </div>
                    <p class="text-xs text-ink-500">Play it and press <b>Here</b>, or type a time such as 1:30. The whole file is <span x-text="time(trimming.info.seconds)"></span> long.</p>
                    <p x-show="trimError" class="text-sm font-medium text-red-700" x-text="trimError"></p>
                    <div class="flex flex-wrap justify-end gap-2">
                        <button type="button" class="btn btn-ghost" x-on:click="saveTrim(true)">The whole file</button>
                        <button type="button" class="btn btn-primary" x-on:click="saveTrim(false)" data-convert-trim-save><x-lucide-check class="size-4" /> Keep this part</button>
                    </div>
                </div>
            </template>
        </x-ui.modal>
    </div>

    <x-slot:scripts>
        <script src="{{ $v('meet-app/js/meet-rec-files.js') }}"></script>
        <script src="{{ $v('studio-app/js/studio-convert.js') }}"></script>
        <script>
            window.videoConverter = (config) => {
                const X = window.MeetlyConvert;
                X.setup(config);
                const KEY = 'meetly.converter';
                const saved = (() => {
                    try {
                        return JSON.parse(localStorage.getItem(KEY) || '{}');
                    } catch (e) {
                        return {};
                    }
                })();
                let seq = 0, signal = null;
                const plans = new WeakMap();

                return {
                    formats: X.FORMATS,
                    presets: X.PRESETS,
                    resolutions: X.RESOLUTIONS,
                    rates: X.RATES,
                    sounds: X.SOUNDS,
                    fitSizes: X.FIT_SIZES,
                    canFolder: X.canFolder,
                    choice: Object.assign({ format: 'mp4', preset: 'balanced', fitMb: 25, resolution: 0, fps: 0, sound: 'keep' }, saved),
                    items: [],
                    folder: null,
                    busy: false,
                    more: false,
                    dragging: false,
                    missing: X.missing('video'),
                    rec: config.recording,
                    recState: config.recording ? 'checking' : null,
                    recFiles: {},
                    trimming: null,
                    trimStart: '',
                    trimEnd: '',
                    trimNow: 0,
                    trimError: '',

                    async start() {
                        if (!(this.choice.format in X.FORMATS)) this.choice.format = 'mp4';
                        if (!(this.choice.preset in X.PRESETS)) this.choice.preset = 'balanced';
                        this.folder = await X.savedFolder().catch(() => null);
                        if (this.rec) this.lookForRecording();
                        addEventListener('beforeunload', (e) => {
                            if (this.busy) e.preventDefault();
                        });
                    },

                    // words
                    bytes: X.bytes,
                    describe: X.describe,
                    saved: X.saved,
                    left: X.left,
                    time(s, tenths) {
                        if (!tenths) return X.time(s);
                        s = Math.max(0, Number(s) || 0);
                        return X.time(Math.floor(s)) + '.' + Math.floor((s * 10) % 10);
                    },

                    set(key, value) {
                        this.choice[key] = value;
                        this.remember();
                    },
                    remember() {
                        try {
                            const { format, preset, fitMb, resolution, fps, sound } = this.choice;
                            localStorage.setItem(KEY, JSON.stringify({ format, preset, fitMb, resolution, fps, sound }));
                        } catch (e) { /* asked again next time */ }
                    },
                    choiceFor(it) {
                        return Object.assign({}, this.choice, { trim: it.trim });
                    },
                    planOf(it) {
                        if (!it.info) return null;
                        // read every choice here, so the estimate follows them
                        const c = this.choiceFor(it), key = JSON.stringify(c);
                        const had = plans.get(it.file);
                        if (had && had.key === key) return had.plan;
                        const plan = X.plan(it.info, c);
                        plans.set(it.file, { key, plan });
                        return plan;
                    },
                    todo() {
                        return this.items.filter((it) => ['ready', 'stopped'].includes(it.status) && this.planOf(it) && !this.planOf(it).error);
                    },
                    totalBefore() {
                        return this.todo().reduce((n, it) => n + it.size, 0);
                    },
                    totalAfter() {
                        return this.todo().reduce((n, it) => n + this.planOf(it).bytes, 0);
                    },

                    // files in
                    async choose() {
                        this.add(await X.pickFiles());
                    },
                    dropped(e) {
                        this.dragging = false;
                        const files = Array.from((e.dataTransfer && e.dataTransfer.files) || []);
                        if (files.length) this.add(files);
                    },
                    add(files) {
                        for (const file of files) {
                            if (!/^(video|audio)\//.test(file.type) && !/\.(mp4|m4v|mov|webm|mkv|m4a|mp3|wav|ogg|opus|flac|aac|ts)$/i.test(file.name)) {
                                Meetly.toast('“' + file.name + '” is not a video or sound file.', 'warning');
                                continue;
                            }
                            const it = { id: ++seq, file, name: file.name, size: file.size, info: null, status: 'reading', p: 0, left: null, again: false, error: '', result: null, trim: null };
                            this.items.push(it);
                            this.read(this.items[this.items.length - 1]);
                        }
                    },
                    async read(it) {
                        try {
                            it.info = await X.probe(it.file);
                            if (!it.info.canRead) throw new Error('This browser can’t read the ' + (it.info.hasVideo ? 'video' : 'sound') + ' in this file (' + X.codecName(it.info.hasVideo ? it.info.videoCodec : it.info.audioCodec) + ').');
                            it.status = 'ready';
                            if (!it.info.hasVideo && X.FORMATS[this.choice.format].kind === 'video' && this.items.every((o) => !o.info || !o.info.hasVideo)) this.set('format', 'm4a');
                        } catch (e) {
                            it.status = 'failed';
                            it.error = e.message || 'This file can’t be read.';
                        }
                    },
                    remove(it) {
                        if (it.url) URL.revokeObjectURL(it.url);
                        this.items = this.items.filter((o) => o !== it);
                    },

                    // where they go
                    async chooseFolder() {
                        try {
                            const dir = await X.pickFolder(this.folder || undefined);
                            if (dir) this.folder = dir;
                        } catch (e) {
                            Meetly.toast(e.message, 'error');
                        }
                    },

                    // making them
                    async convertAll() {
                        if (this.busy) return;
                        let target = null;
                        if (this.folder) {
                            if (await X.allowed(this.folder)) target = { dir: this.folder };
                            else {
                                Meetly.toast('The browser did not let LemonJuice write in “' + this.folder.name + '”. Choose the folder again, or allow it.', 'error');
                                return;
                            }
                        }
                        const list = this.todo();
                        list.forEach((it) => (it.status = 'waiting'));
                        this.busy = true;
                        signal = { aborted: false };
                        let made = 0;
                        for (const it of list) {
                            if (signal.aborted) {
                                it.status = 'ready';
                                continue;
                            }
                            it.status = 'working';
                            it.p = 0;
                            it.left = null;
                            it.again = false;
                            try {
                                const got = await X.convert(it.file, this.choiceFor(it), {
                                    info: it.info, target, signal,
                                    onProgress: (x) => {
                                        it.p = x.p || 0;
                                        it.left = x.left;
                                        if (x.again) it.again = true;
                                        document.title = Math.round(it.p * 100) + '% · Video converter';
                                    },
                                });
                                it.result = got;
                                it.status = 'done';
                                made++;
                                if (!got.handle) X.download(got.file, got.name);
                            } catch (e) {
                                if (e instanceof X.Stop) it.status = 'stopped';
                                else {
                                    console.error('Converter: not converted', e);
                                    it.status = 'failed';
                                    it.error = e.message || 'It could not be converted.';
                                }
                            }
                        }
                        this.busy = false;
                        signal = null;
                        document.title = 'Video converter · ' + @js(config('app.name'));
                        if (made) Meetly.toast(made === 1 ? 'Converted: the new file is ' + (target ? 'in “' + target.dir.name + '”.' : 'in your Downloads.') : made + ' files converted.', 'success');
                    },
                    stop() {
                        if (signal) signal.aborted = true;
                    },
                    downloadAgain(it) {
                        if (it.result) X.download(it.result.file, it.result.name);
                    },

                    // trim
                    openTrim(it) {
                        if (!it.url) it.url = URL.createObjectURL(it.file);
                        this.trimming = it;
                        this.trimStart = it.trim ? this.time(it.trim.start, true) : '';
                        this.trimEnd = it.trim ? this.time(it.trim.end, true) : '';
                        this.trimNow = 0;
                        this.trimError = '';
                        this.$dispatch('open-modal', 'convert-trim');
                    },
                    seconds(text) {
                        const t = String(text || '').trim();
                        if (!t) return null;
                        if (!/^\d+(:\d{1,2}){0,2}([.,]\d+)?$/.test(t)) return NaN;
                        return t.replace(',', '.').split(':').reduce((n, part) => n * 60 + Number(part), 0);
                    },
                    saveTrim(whole) {
                        const it = this.trimming;
                        if (!it) return;
                        if (whole) it.trim = null;
                        else {
                            const a = this.seconds(this.trimStart), b = this.seconds(this.trimEnd);
                            const start = a == null ? 0 : a, end = b == null ? it.info.seconds : b;
                            if (Number.isNaN(start) || Number.isNaN(end)) return (this.trimError = 'Type the times like 1:30 or 75.');
                            if (end - start < 0.5) return (this.trimError = 'The end has to be at least half a second after the start.');
                            if (start >= it.info.seconds) return (this.trimError = 'The start is after the end of the file (' + X.time(it.info.seconds) + ').');
                            it.trim = start <= 0.05 && end >= it.info.seconds - 0.05 ? null : { start, end: Math.min(end, it.info.seconds) };
                        }
                        ['trimPlayer', 'trimSound'].forEach((r) => this.$refs[r] && this.$refs[r].pause());
                        this.$dispatch('close-modal', 'convert-trim');
                    },

                    // a recording from the Recordings page
                    recLine() {
                        return {
                            checking: 'Looking for its file on this computer…',
                            permission: 'Your browser needs your OK before LemonJuice can open it' + (this.recFiles[this.rec.id] && this.recFiles[this.rec.id].folder ? ' from “' + this.recFiles[this.rec.id].folder + '”' : '') + '.',
                            missing: 'Its file isn’t where it was saved. Show where it is.',
                            unsupported: 'In this browser, show where its file is.',
                            found: 'Its file is on the list.',
                        }[this.recState] || '';
                    },
                    async lookForRecording() {
                        const Files = window.MeetlyRecFiles;
                        if (!Files || !Files.supported) return (this.recState = 'unsupported');
                        this.recState = 'checking';
                        await Files.check([this.rec], this.recFiles).catch(() => null);
                        const f = this.recFiles[this.rec.id] || { state: 'missing' };
                        this.recState = f.state === 'found' ? 'found' : f.state === 'permission' ? 'permission' : 'missing';
                        if (this.recState === 'found') this.addRecording(Files.file(this.rec.id));
                    },
                    async allowRecording() {
                        if (await window.MeetlyRecFiles.allow()) this.lookForRecording();
                    },
                    async findRecording() {
                        const Files = window.MeetlyRecFiles;
                        if (Files && Files.supported) {
                            try {
                                if (await Files.pick(this.rec, this.recFiles)) {
                                    this.recState = 'found';
                                    this.addRecording(Files.file(this.rec.id));
                                }
                            } catch (e) {
                                Meetly.toast(e.message, 'error');
                            }
                            return;
                        }
                        const [file] = await X.pickFiles(true);
                        if (file) {
                            this.recState = 'found';
                            this.addRecording(file);
                        }
                    },
                    addRecording(file) {
                        if (file && !this.items.some((it) => it.file === file)) this.add([file]);
                    },
                };
            };
        </script>
    </x-slot:scripts>
</x-layouts.app>
