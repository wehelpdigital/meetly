{{--
    One recording (RecordingController@show). The frame is here; what is in
    it comes from recordings.data and is drawn by public/meet-app/js/meet-recording.js:
    the player, rename, downloads, the transcript (speakers, search, click to
    seek), the AI summary (Summarize: overview, key points, decisions, action
    items, chapters, quotes), highlight clips (play, cut into their own file in
    this browser, download), the edited copy and the share page switch.
--}}
@php
    use App\Services\Media\MediaStorage;
    $icons = ['play', 'pause', 'scissors', 'download', 'trash-2', 'pencil', 'copy', 'sparkles', 'loader-circle', 'check', 'file-text', 'refresh-cw', 'plus', 'external-link',
        'link', 'clock', 'lightbulb', 'circle-alert', 'triangle-alert', 'info', 'lock', 'globe', 'film', 'save', 'x', 'crown', 'captions', 'mic', 'video', 'quote', 'list',
        'tag', 'circle-check', 'unlink', 'arrow-up-right', 'hard-drive', 'settings'];
@endphp
<x-layouts.app :title="$rec->title ?: 'Recording'">
    <x-slot:head>
        <link rel="stylesheet" href="{{ MediaStorage::versioned('meet-app/css/meet-recording.css') }}">
    </x-slot:head>

    <a href="{{ route('recordings.index') }}" class="mb-4 inline-flex items-center gap-1.5 text-sm font-semibold text-ink-500 hover:text-ink-900"><x-lucide-arrow-left class="size-4" /> All recordings</a>

    <div id="meetRec" class="grid gap-6 xl:grid-cols-12">
        {{-- Player, title, actions --}}
        <section class="card overflow-hidden xl:col-span-7" aria-labelledby="mrTitle">
            <div class="mr-player"><video id="mrVideo" controls playsinline preload="metadata"></video></div>
            <div class="p-5 sm:p-6">
                <div class="flex items-start gap-2">
                    <h1 id="mrTitle" class="min-w-0 flex-1 text-xl font-extrabold tracking-tight break-words text-ink-900 sm:text-2xl">{{ $rec->title ?: 'Untitled recording' }}</h1>
                    <button type="button" id="mrRename" class="btn btn-ghost btn-sm shrink-0" aria-label="Rename"><x-lucide-pencil class="size-4" /><span class="hidden sm:inline">Rename</span></button>
                </div>
                <p id="mrMeta" class="mt-1 text-sm text-ink-500"></p>

                <div class="mt-4 flex flex-wrap gap-2">
                    <div class="relative" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
                        <button type="button" id="mrDownloadBtn" class="btn btn-light btn-sm" x-on:click="open = !open" :aria-expanded="open" aria-haspopup="menu" disabled><x-lucide-download class="size-4" /> Download <x-lucide-chevron-down class="size-3.5" /></button>
                        <div x-show="open" x-cloak x-transition.origin.top.left role="menu" class="absolute left-0 z-20 mt-2 w-60 rounded-2xl bg-white p-2 shadow-lift ring-1 ring-ink-100">
                            <a id="mrDownloadOriginal" href="#" role="menuitem" class="flex items-start gap-2 rounded-xl px-3 py-2 text-sm hover:bg-ink-50" x-on:click="open = false">
                                <x-lucide-film class="mt-0.5 size-4 text-ink-500" /><span><span class="block font-semibold text-ink-900">Original</span><span id="mrDownloadOriginalInfo" class="block text-xs text-ink-500"></span></span>
                            </a>
                            <a id="mrDownloadEdited" href="#" role="menuitem" class="flex items-start gap-2 rounded-xl px-3 py-2 text-sm hover:bg-ink-50" hidden x-on:click="open = false">
                                <x-lucide-scissors class="mt-0.5 size-4 text-ink-500" /><span><span class="block font-semibold text-ink-900">Edited copy</span><span id="mrDownloadEditedInfo" class="block text-xs text-ink-500"></span></span>
                            </a>
                        </div>
                    </div>
                    <a id="mrEditCopy" href="{{ route('recordings.edit', ['id' => $rec->id]) }}" class="btn btn-primary btn-sm" title="Split, cut, move, mute or blur parts in a copy (the original stays as it is)"><x-lucide-scissors class="size-4" /> Edit a copy</a>
                    <button type="button" id="mrShareJump" class="btn btn-light btn-sm"><x-lucide-globe class="size-4" /> Share</button>
                    <button type="button" id="mrDelete" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700"><x-lucide-trash-2 class="size-4" /> Delete</button>
                </div>
                <div id="mrStatus" class="mt-4 space-y-2 empty:hidden"></div>
            </div>
        </section>

        {{-- Transcript --}}
        {{-- on wide screens the player sets the row height and the transcript scrolls inside it --}}
        <section class="card relative xl:col-span-5 xl:min-h-[34rem]" aria-labelledby="mrTranscriptTitle">
            <div class="flex flex-col p-5 sm:p-6 xl:absolute xl:inset-0">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="mrTranscriptTitle" class="flex items-center gap-2 text-lg font-bold text-ink-900"><x-lucide-file-text class="size-5 text-brand-600" /> Transcript</h2>
                    <div class="flex gap-2">
                        <button type="button" id="mrCopyTranscript" class="btn btn-ghost btn-sm" disabled><x-lucide-copy class="size-4" /> Copy</button>
                        <button type="button" id="mrTranscribe" class="btn btn-light btn-sm"><x-lucide-refresh-cw class="size-4" /> <span>Transcribe</span></button>
                    </div>
                </div>
                <div class="relative mt-3">
                    <x-lucide-search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-ink-400" />
                    <input type="search" id="mrSearch" class="field py-2 pl-9" placeholder="Search the transcript" aria-label="Search the transcript">
                </div>
                <div id="mrTranscriptNote" class="mt-3 empty:hidden"></div>
                <div id="mrTranscript" class="mr-transcript-box mt-3 min-h-0 flex-1"><div class="mr-empty"><span class="mr-spin"></span></div></div>
            </div>
        </section>

        {{-- Highlight clips --}}
        <section class="card p-5 sm:p-6 xl:col-span-7 xl:self-start" aria-labelledby="mrClipsTitle">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 id="mrClipsTitle" class="flex items-center gap-2 text-lg font-bold text-ink-900"><x-lucide-film class="size-5 text-accent-500" /> Highlight clips</h2>
                    <p class="mt-0.5 text-sm text-ink-500">Short moments worth sharing. Save one as its own video, cut right here in your browser.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" id="mrAddClip" class="btn btn-light btn-sm" title="A new clip from where the player is" disabled><x-lucide-plus class="size-4" /> Add clip from here</button>
                    <button type="button" id="mrFindClips" class="btn btn-primary btn-sm"><x-lucide-sparkles class="size-4" /> Find clips with AI</button>
                </div>
            </div>
            <div id="mrClipsNote" class="mt-4 empty:hidden"></div>
            <div id="mrClips" class="mt-4"></div>
        </section>

        <div class="space-y-6 xl:col-span-5">
            {{-- AI summary (written into the recording's notes) --}}
            <section class="card p-5 sm:p-6" aria-labelledby="mrNotesTitle">
                <div class="flex items-center justify-between gap-2">
                    <h2 id="mrNotesTitle" class="flex items-center gap-2 text-lg font-bold text-ink-900"><x-lucide-sparkles class="size-5 text-brand-600" /> AI summary</h2>
                    <button type="button" id="mrNotesBtn" class="btn btn-primary btn-sm"><x-lucide-sparkles class="size-4" /> <span>Summarize</span></button>
                </div>
                <div id="mrNotes" class="mt-3"></div>
            </section>

            {{-- The edited copy (made in meet-recording-edit) --}}
            <section class="card p-5 sm:p-6" id="mrEditedCard" aria-labelledby="mrEditedTitle">
                <div class="flex items-center justify-between gap-2">
                    <h2 id="mrEditedTitle" class="flex items-center gap-2 text-lg font-bold text-ink-900"><x-lucide-scissors class="size-5 text-brand-600" /> Edited copy</h2>
                    <a id="mrEditAgain" href="{{ route('recordings.edit', ['id' => $rec->id]) }}" class="btn btn-light btn-sm"><x-lucide-pencil class="size-4" /> <span>Edit a copy</span></a>
                </div>
                <div id="mrEdited" class="mt-3"><p class="text-sm text-ink-500">Split it into pieces, cut or move them, mute or blur parts. The original stays as it is.</p></div>
            </section>

            {{-- Share page --}}
            <section class="card p-5 sm:p-6" id="mrShareCard" aria-labelledby="mrShareTitle">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h2 id="mrShareTitle" class="flex items-center gap-2 text-lg font-bold text-ink-900"><x-lucide-globe class="size-5 text-brand-600" /> Share page</h2>
                        <p class="mt-0.5 text-sm text-ink-500">A page anyone with the link can watch: the video, notes, chapters and transcript.</p>
                    </div>
                    <label class="mr-switch mt-1 shrink-0">
                        <input type="checkbox" id="mrShare" role="switch" aria-label="Share page on or off" disabled>
                        <span aria-hidden="true"></span>
                    </label>
                </div>
                <div id="mrShareInfo" class="mt-4"></div>
            </section>
        </div>
    </div>

    {{-- Confirm (deleting a recording, a clip or the edited copy) --}}
    <dialog id="mrConfirm" class="mr-dialog" aria-labelledby="mrConfirmTitle">
        <form method="dialog" class="p-6">
            <div class="flex items-start gap-4">
                <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-red-50 text-red-600 ring-1 ring-red-100"><x-lucide-trash-2 class="size-5" /></span>
                <div class="min-w-0">
                    <h2 id="mrConfirmTitle" class="text-lg font-bold text-ink-900">Delete</h2>
                    <p id="mrConfirmText" class="mt-1 text-sm text-ink-600"></p>
                </div>
            </div>
            <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <button type="submit" value="cancel" class="btn btn-light">Cancel</button>
                <button type="button" id="mrConfirmGo" class="btn btn-danger">Delete</button>
            </div>
        </form>
    </dialog>

    @include('recordings.partials.icons', ['icons' => $icons])

    <x-slot:scripts>
        <script>window.MEET_REC = @json($config);</script>
        <script src="{{ MediaStorage::versioned('studio-app/js/studio-core.js') }}"></script>
        <script src="{{ MediaStorage::versioned('meet-app/js/meet-recording.js') }}"></script>
    </x-slot:scripts>
</x-layouts.app>
