{{--
    "Edit a copy" (RecordingController@editor): a full-width editor page of its
    own (no app sidebar: the timeline needs the room). The frame is here; the
    editor itself is public/meet-app/js/meet-recording-edit.js (split, cut,
    move, trim, mute, blur / pixelate boxes, layers of pictures, videos and
    titles over the picture, colour looks, vignettes and fades, an autosaved
    draft, and the copy made in this browser with Mediabunny, then saved to the
    library). The original recording is never changed.
--}}
@php
    use App\Services\Media\MediaStorage;
    $icons = ['play', 'pause', 'scissors', 'trash-2', 'pencil', 'check', 'cloud', 'info', 'log-in', 'film', 'between-horizontal-start', 'triangle-alert', 'circle-alert',
        'video-off', 'volume-2', 'volume-x', 'chevron-up', 'chevron-down', 'locate-fixed', 'eye', 'eye-off', 'undo-2', 'file-text', 'loader-circle', 'square-dashed',
        'image', 'image-plus', 'video', 'type', 'layers', 'lock', 'lock-open', 'copy', 'arrow-up', 'arrow-down', 'sparkles', 'picture-in-picture-2', 'upload',
        'sun', 'aperture', 'sunrise', 'sunset', 'arrow-up-from-line', 'arrow-down-to-line', 'library', 'plus', 'palette'];
    $title = $rec->title ?: 'Recording';
@endphp
<!DOCTYPE html>
<html lang="en-PH" class="h-full bg-ink-50">
<head>
    @include('partials.head')
    <x-seo :title="'Edit a copy · ' . $title" noindex />
    <link rel="stylesheet" href="{{ MediaStorage::versioned('meet-app/css/meet-recording.css') }}">
    <link rel="stylesheet" href="{{ MediaStorage::versioned('meet-app/css/meet-recording-edit.css') }}">
</head>
<body class="min-h-full" x-data>
    {{-- Head: back, what it is, the lengths and the draft, make the copy --}}
    <header class="sticky top-0 z-30 border-b border-ink-100 bg-white/90 backdrop-blur-xl">
        <div class="mx-auto flex max-w-[1680px] items-center gap-3 px-3 py-2.5 sm:px-5">
            <a href="{{ route('recordings.show', ['id' => $rec->id]) }}" class="btn btn-ghost btn-sm shrink-0 px-2 sm:px-3" aria-label="Back to the recording"><x-lucide-arrow-left class="size-4" /><span class="hidden sm:inline">Back</span></a>
            <div class="min-w-0 flex-1">
                <p class="flex items-center gap-1.5 text-[11px] font-bold tracking-wide text-brand-600 uppercase"><x-lucide-scissors class="size-3.5" /> Edit a copy</p>
                <h1 id="reTitle" class="truncate text-base font-extrabold text-ink-900 sm:text-lg">{{ $title }}</h1>
                <p class="re-stats">
                    <span>Original <b id="reOrig">–</b></span>
                    <x-lucide-arrow-right class="size-3.5 text-ink-300" />
                    <span>Copy <b id="reEdited">–</b> <span id="reGone"></span></span>
                    <span class="re-dot hidden md:inline">·</span>
                    <span id="reCounts" class="hidden md:inline"></span>
                    <span class="re-dot hidden sm:inline">·</span>
                    <span id="reSaved" class="hidden sm:inline"></span>
                </p>
            </div>
            <button type="button" class="btn btn-primary btn-sm shrink-0 sm:px-4 sm:py-2.5 sm:text-sm" id="reMake" title="Make the edited copy in this browser and save it to your library"><x-lucide-film class="size-4" /> <span class="hidden min-[400px]:inline">Make the copy</span><span class="min-[400px]:hidden">Make</span></button>
        </div>
    </header>

    <main id="meetEdit" class="re-loading mx-auto max-w-[1680px] px-3 pt-4 pb-10 sm:px-5">
        {{-- Phones: it works, but a bigger screen is nicer --}}
        <div class="re-phone-note mb-4 items-start gap-3 rounded-2xl bg-brand-50 p-3.5 text-sm text-brand-800 ring-1 ring-brand-100" x-data="{ shown: localStorage.getItem('meetly.editor.phoneNote') !== 'off' }" x-show="shown" x-cloak>
            <x-lucide-monitor-smartphone class="mt-0.5 size-5 shrink-0" />
            <p class="flex-1">Editing is best on a bigger screen (a tablet or a computer). It still works here: tap Split, tap a piece to choose it, and drag the timeline to scroll it.</p>
            <button type="button" class="-m-1 rounded-lg p-1 text-brand-600 hover:bg-brand-100" aria-label="Dismiss" x-on:click="shown = false; localStorage.setItem('meetly.editor.phoneNote', 'off')"><x-lucide-x class="size-4" /></button>
        </div>

        <div id="reSupport"></div>
        <div class="re-alert is-info d-none" id="reHasCopy"><x-lucide-info class="mr-ico" /><span></span></div>

        <div id="reLoading" class="card grid place-items-center px-6 py-16 text-center">
            <div><span class="mr-spin"></span><p class="mt-3 font-semibold text-ink-900">Loading the recording…</p></div>
        </div>

        <div class="re-main">
            {{-- The picture, play controls and the tools --}}
            <section class="card re-stage-card p-3 sm:p-4" aria-label="Preview and tools">
                <div class="re-stage" id="reStage">
                    <video id="reVideo" playsinline preload="metadata"></video>
                    {{-- blur boxes, then the vignette, layers and fades (drawn like the copy draws them), then the layers' frames to move them --}}
                    <div class="re-boxes" id="reBoxes"></div>
                    <canvas class="re-over" id="reOver" aria-hidden="true"></canvas>
                    <div class="re-lboxes" id="reLayerBoxes"></div>
                    <div class="re-badge d-none" id="reBadge"></div>
                    <div class="re-hint d-none" id="reHint"></div>
                    <div class="re-stage-msg d-none" id="reStageMsg"></div>
                </div>
                {{-- the colour look on the preview: one colour matrix in sRGB, the same one the copy is made with --}}
                <svg class="re-svg" width="0" height="0" aria-hidden="true" focusable="false">
                    <filter id="reLookF" color-interpolation-filters="sRGB" x="0" y="0" width="100%" height="100%">
                        <feColorMatrix id="reLookM" type="matrix" values="1 0 0 0 0 0 1 0 0 0 0 0 1 0 0 0 0 0 1 0" />
                    </filter>
                </svg>
                {{-- the video layers' players (drawn on the preview, heard when their sound is on) --}}
                <div class="re-clips" id="reClips" aria-hidden="true"></div>

                <div class="re-transport">
                    <div class="re-group" role="group" aria-label="Play">
                        <button type="button" class="re-btn" id="reStart" title="To the start (Home)" aria-label="To the start"><x-lucide-skip-back class="mr-ico" /></button>
                        <button type="button" class="re-btn" id="reBack" title="Back 5 s (J)" aria-label="Back 5 seconds"><x-lucide-rewind class="mr-ico" /></button>
                        <button type="button" class="re-btn re-btn-play" id="rePlay" title="Play / pause (Space)" aria-label="Play" data-icon="play"><x-lucide-play class="mr-ico" /></button>
                        <button type="button" class="re-btn" id="reFwd" title="Forward 5 s (L)" aria-label="Forward 5 seconds"><x-lucide-fast-forward class="mr-ico" /></button>
                        <button type="button" class="re-btn" id="reEnd" title="To the end (End)" aria-label="To the end"><x-lucide-skip-forward class="mr-ico" /></button>
                    </div>
                    <div class="re-clock">
                        <span class="font-bold text-ink-900" id="reClock">0:00 / 0:00</span>
                        <span class="text-xs text-ink-500" id="reClockOut"></span>
                    </div>
                    <div class="ml-auto flex items-center gap-3">
                        <label class="flex cursor-pointer items-center gap-2 text-sm font-semibold text-ink-700" title="Play the pieces in the copy's order and silence muted parts">
                            <span class="mr-switch"><input type="checkbox" id="reAsEdited" role="switch" checked><span aria-hidden="true"></span></span>
                            <span class="hidden sm:inline">Play as edited</span><span class="sm:hidden">As edited</span>
                        </label>
                        <button type="button" class="re-btn" id="reSound" title="Sound on / off" aria-label="Sound on or off" aria-pressed="false"><x-lucide-volume-2 class="mr-ico" /></button>
                    </div>
                </div>

                <div class="re-tools">
                    <div class="re-group" role="group" aria-label="Choose a part">
                        <button type="button" class="re-btn re-btn-text" id="reIn" title="Mark the start of a part (I)"><x-lucide-log-in class="mr-ico" /> In <kbd>I</kbd></button>
                        <button type="button" class="re-btn re-btn-text" id="reOut" title="Mark the end of a part (O)"><x-lucide-log-out class="mr-ico" /> Out <kbd>O</kbd></button>
                    </div>
                    <button type="button" class="re-tool is-dark" id="reSplit" title="Split the piece at the player into two pieces (S)"><x-lucide-square-split-horizontal class="mr-ico" /> Split <kbd>S</kbd></button>
                    <button type="button" class="re-tool is-cut" id="reCut" title="Remove the chosen part or the chosen piece from the copy (X or Delete)"><x-lucide-scissors class="mr-ico" /> Cut <kbd>X</kbd></button>
                    <button type="button" class="re-tool is-mute" id="reMute" title="Silence the chosen part (M)"><x-lucide-volume-x class="mr-ico" /> Mute <kbd>M</kbd></button>
                    <button type="button" class="re-tool is-blur" id="reBlur" title="Drag a box over the picture to blur it (B)"><x-lucide-square-dashed class="mr-ico" /> Blur <kbd>B</kbd></button>
                    <div class="re-group" role="group" aria-label="Add a layer or an effect">
                        <button type="button" class="re-btn re-btn-text" id="reAddImage" title="Put a picture or a logo from your library over the video"><x-lucide-image-plus class="mr-ico" /> Logo</button>
                        <button type="button" class="re-btn re-btn-text" id="reAddVideo" title="Put a video from your library on top (picture in picture)"><x-lucide-picture-in-picture-2 class="mr-ico" /> Video</button>
                        <button type="button" class="re-btn re-btn-text" id="reAddText" title="Write a title over the video (T)"><x-lucide-type class="mr-ico" /> Text <kbd>T</kbd></button>
                        <button type="button" class="re-btn re-btn-text" id="reFxOpen" title="Colour looks, vignette, fade in and out"><x-lucide-sparkles class="mr-ico" /> Effects</button>
                    </div>
                    <div class="re-group" role="group" aria-label="Trim">
                        <button type="button" class="re-btn re-btn-text" id="reTrimStart" title="Remove everything of the copy before the player"><x-lucide-arrow-left-to-line class="mr-ico" /> Trim start</button>
                        <button type="button" class="re-btn re-btn-text" id="reTrimEnd" title="Remove everything of the copy after the player">Trim end <x-lucide-arrow-right-to-line class="mr-ico" /></button>
                    </div>
                    <div class="re-group" role="group" aria-label="Undo">
                        <button type="button" class="re-btn" id="reUndo" title="Undo (U or Ctrl+Z)" aria-label="Undo"><x-lucide-undo-2 class="mr-ico" /></button>
                        <button type="button" class="re-btn" id="reRedo" title="Redo (Shift+U)" aria-label="Redo"><x-lucide-redo-2 class="mr-ico" /></button>
                    </div>
                    <div class="relative" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.stop="open = false">
                        <button type="button" class="re-btn re-btn-text" x-on:click="open = !open" :aria-expanded="open" aria-haspopup="menu"><x-lucide-wand-sparkles class="mr-ico" /> Helpers <x-lucide-chevron-down class="mr-ico" /></button>
                        <div x-show="open" x-cloak x-transition.origin.top.left role="menu" class="absolute left-0 z-20 mt-2 w-72 rounded-2xl bg-white p-2 shadow-lift ring-1 ring-ink-100 sm:right-0 sm:left-auto">
                            <button type="button" role="menuitem" class="flex w-full items-center gap-2.5 rounded-xl px-3 py-2 text-left text-sm font-semibold text-ink-700 hover:bg-ink-50" id="reScreens" x-on:click="open = false"><x-lucide-monitor class="size-4 text-ink-500" /> Blur every screen share</button>
                            <button type="button" role="menuitem" class="flex w-full items-center gap-2.5 rounded-xl px-3 py-2 text-left text-sm font-semibold text-ink-700 hover:bg-ink-50" id="reSilence" x-on:click="open = false"><x-lucide-audio-lines class="size-4 text-ink-500" /> Remove the silent start and end</button>
                            <button type="button" role="menuitem" class="flex w-full items-center gap-2.5 rounded-xl px-3 py-2 text-left text-sm font-semibold text-ink-700 hover:bg-ink-50" id="reOrder" x-on:click="open = false"><x-lucide-list-ordered class="size-4 text-ink-500" /> Put the pieces back in order</button>
                        </div>
                    </div>
                    <div class="re-sel" id="reSel"></div>
                </div>
            </section>

            {{-- The edits and the transcript --}}
            <section class="card re-side" x-data="{ tab: 'edits' }" x-on:re-tab.window="tab = $event.detail" aria-label="Edits, layers, effects and transcript">
                <div class="re-tabs" role="tablist">
                    <button type="button" role="tab" :aria-selected="tab === 'edits'" :class="tab === 'edits' && 'is-on'" x-on:click="tab = 'edits'"><x-lucide-list-video class="size-4" /> Edits</button>
                    <button type="button" role="tab" :aria-selected="tab === 'layers'" :class="tab === 'layers' && 'is-on'" x-on:click="tab = 'layers'"><x-lucide-layers class="size-4" /> Layers <span class="re-count" id="reLayersN">0</span></button>
                    <button type="button" role="tab" :aria-selected="tab === 'fx'" :class="tab === 'fx' && 'is-on'" x-on:click="tab = 'fx'"><x-lucide-sparkles class="size-4" /> Effects <span class="re-count" id="reEffectsN">0</span></button>
                    <button type="button" role="tab" :aria-selected="tab === 'tr'" :class="tab === 'tr' && 'is-on'" x-on:click="tab = 'tr'"><x-lucide-file-text class="size-4" /> Transcript</button>
                </div>
                <div class="re-side-body">
                    <div x-show="tab === 'edits'" role="tabpanel" id="reEditsTab">
                        <div id="reEdits">
                            <p class="mb-3 text-xs text-ink-500"><x-lucide-clock class="mr-ico" /> Times in this list are times of the original recording.</p>
                            <section class="re-sec">
                                <h2 class="re-sec-h"><span class="re-chip re-chip-piece"></span>Pieces, in the copy’s order <span class="re-count" id="rePiecesN">0</span></h2>
                                <div id="rePieces"></div>
                            </section>
                            <section class="re-sec">
                                <h2 class="re-sec-h"><span class="re-chip re-chip-cuts"></span>Removed <span class="re-count" id="reRemovedN">0</span></h2>
                                <div id="reRemoved"></div>
                            </section>
                            <section class="re-sec">
                                <h2 class="re-sec-h"><span class="re-chip re-chip-mutes"></span>Muted <span class="re-count" id="reMutesN">0</span></h2>
                                <div id="reMutes"></div>
                            </section>
                            <section class="re-sec">
                                <h2 class="re-sec-h"><span class="re-chip re-chip-blur"></span>Blurs <span class="re-count" id="reBlursN">0</span></h2>
                                <div id="reBlurs"></div>
                            </section>
                            <details class="re-keys">
                                <summary>Keyboard keys</summary>
                                <div class="mt-2 text-xs text-ink-700">
                                    <div><kbd>Space</kbd> play / pause · <kbd>J</kbd> <kbd>L</kbd> 5 s back / on · <kbd>K</kbd> pause</div>
                                    <div><kbd>←</kbd> <kbd>→</kbd> 1 s (<kbd>Shift</kbd> 5 s) · <kbd>,</kbd> <kbd>.</kbd> one frame</div>
                                    <div><kbd>S</kbd> split at the player · <kbd>Delete</kbd> remove the chosen piece or part · <kbd>[</kbd> <kbd>]</kbd> move the chosen piece</div>
                                    <div><kbd>I</kbd> <kbd>O</kbd> mark in / out · <kbd>X</kbd> cut · <kbd>M</kbd> mute · <kbd>B</kbd> blur · <kbd>T</kbd> text</div>
                                    <div><kbd>U</kbd> undo · <kbd>Shift</kbd>+<kbd>U</kbd> redo · <kbd>+</kbd> <kbd>-</kbd> <kbd>0</kbd> zoom · <kbd>Esc</kbd> clear</div>
                                    <div>A chosen layer: <kbd>Delete</kbd> removes it · <kbd>Shift</kbd> while pulling a corner frees its shape</div>
                                </div>
                            </details>
                        </div>
                    </div>
                    <div x-show="tab === 'layers'" x-cloak role="tabpanel" id="reLayersTab">
                        <p class="re-panel-note"><x-lucide-clock class="mr-ico" /> Layers sit over the picture, the top one first. Their times are times of the copy.</p>
                        <div class="re-add-row">
                            <button type="button" class="re-add" data-add="image"><x-lucide-image-plus class="mr-ico" /> Picture / logo</button>
                            <button type="button" class="re-add" data-add="video"><x-lucide-picture-in-picture-2 class="mr-ico" /> Video on top</button>
                            <button type="button" class="re-add" data-add="text"><x-lucide-type class="mr-ico" /> Text</button>
                        </div>
                        <div id="reLayers"></div>
                    </div>
                    <div x-show="tab === 'fx'" x-cloak role="tabpanel" id="reEffectsTab">
                        <p class="re-panel-note"><x-lucide-clock class="mr-ico" /> Effects cover the whole copy, or the part chosen on the timeline when you add one.</p>
                        <h2 class="re-sec-h"><x-lucide-palette class="mr-ico" /> Colour look</h2>
                        <div class="re-look-row">
                            <button type="button" class="re-look" data-look="bw"><span class="re-swatch is-bw"></span>Black &amp; white</button>
                            <button type="button" class="re-look" data-look="sepia"><span class="re-swatch is-sepia"></span>Sepia</button>
                            <button type="button" class="re-look" data-look="warm"><span class="re-swatch is-warm"></span>Warm</button>
                            <button type="button" class="re-look" data-look="cool"><span class="re-swatch is-cool"></span>Cool</button>
                            <button type="button" class="re-look" data-look="vintage"><span class="re-swatch is-vintage"></span>Vintage</button>
                            <button type="button" class="re-look" data-look="vivid"><span class="re-swatch is-vivid"></span>Vivid</button>
                            <button type="button" class="re-look" data-look="matte"><span class="re-swatch is-matte"></span>Matte</button>
                            <button type="button" class="re-look" data-look="none"><span class="re-swatch is-adjust"></span>Adjust</button>
                        </div>
                        <div class="re-add-row">
                            <button type="button" class="re-add" data-fx="vignette"><x-lucide-aperture class="mr-ico" /> Vignette</button>
                            <button type="button" class="re-add" data-fx="in"><x-lucide-sunrise class="mr-ico" /> Fade in</button>
                            <button type="button" class="re-add" data-fx="out"><x-lucide-sunset class="mr-ico" /> Fade out</button>
                        </div>
                        <div id="reEffects"></div>
                    </div>
                    <div x-show="tab === 'tr'" x-cloak role="tabpanel" id="reTrTab">
                        <div class="re-tr-tools d-none" id="reTrTools">
                            <input type="search" class="field py-2" id="reTrSearch" placeholder="Search the transcript" aria-label="Search the transcript">
                            <div class="mt-2 flex items-center gap-2">
                                <button type="button" class="btn btn-danger btn-sm" id="reTrCut" disabled><x-lucide-scissors class="size-3.5" /> Cut these lines</button>
                                <button type="button" class="btn btn-ghost btn-sm d-none" id="reTrClear">Clear ticks</button>
                            </div>
                        </div>
                        <div id="reTrList"></div>
                    </div>
                </div>
            </section>
        </div>

        {{-- The timeline: the copy, its pieces end to end --}}
        <section class="card re-tl-card p-3 sm:p-4" aria-label="Timeline">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <div class="re-legend">
                    <span class="font-bold text-ink-900"><x-lucide-film class="mr-ico" /> The copy</span>
                    <span><span class="re-chip re-chip-piece"></span>Piece</span>
                    <span><span class="re-chip re-chip-mutes"></span>Muted</span>
                    <span><span class="re-chip re-chip-blur"></span>Blur</span>
                    <span><span class="re-chip re-chip-pix"></span>Pixelate</span>
                    <span><span class="re-chip re-chip-lay"></span>Layer</span>
                    <span><span class="re-chip re-chip-fx"></span>Effect</span>
                    <span class="re-legend-help hidden lg:inline">Click a piece to choose it · drag it to move it · drag its edges to trim · drag along the time ruler to choose a part · Ctrl + wheel to zoom</span>
                </div>
                <div class="re-group" role="group" aria-label="Zoom">
                    <button type="button" class="re-btn" id="reZoomOut" title="Zoom out (-)" aria-label="Zoom out"><x-lucide-zoom-out class="mr-ico" /></button>
                    <button type="button" class="re-btn" id="reZoomFit" title="The whole copy (0)" aria-label="Show the whole copy"><x-lucide-move-horizontal class="mr-ico" /></button>
                    <button type="button" class="re-btn" id="reZoomIn" title="Zoom in (+)" aria-label="Zoom in"><x-lucide-zoom-in class="mr-ico" /></button>
                </div>
            </div>
            <div class="re-tl" id="reTl"><div class="re-tl-inner" id="reTlInner"><canvas id="reTlCanvas"></canvas></div></div>
        </section>
    </main>

    {{-- Making the copy --}}
    <dialog id="reMakeModal" class="mr-dialog" aria-labelledby="reMakeTitle">
        <div class="p-6">
            <div class="flex items-center gap-3">
                <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-brand-50 text-brand-600 ring-1 ring-brand-100"><x-lucide-film class="size-5" /></span>
                <h2 class="text-lg font-bold text-ink-900" id="reMakeTitle">Making the copy…</h2>
            </div>
            <div class="mt-5 h-3 overflow-hidden rounded-full bg-ink-100" role="progressbar" aria-label="Progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                <div class="h-full rounded-full bg-gradient-to-r from-brand-500 to-accent-500 transition-[width] duration-300" id="reMakeBar" style="width: 0%"></div>
            </div>
            <p class="mt-3 font-semibold text-ink-900" id="reMakeLine"></p>
            <p class="text-sm text-ink-500" id="reMakeSub"></p>
            <div class="re-alert is-error mt-4 d-none" id="reMakeError"></div>
            <p class="mt-4 text-xs text-ink-500">Keep this tab open. Your browser makes the copy on this device, then saves it to your library. The original recording is not changed.</p>
            <div class="mt-5 flex justify-end">
                <span class="d-none" id="reMakeDone"></span>
                <button type="button" class="btn btn-light" id="reMakeCancel">Cancel</button>
            </div>
        </div>
    </dialog>

    {{-- A picture or a video for a layer: the owner's library, or a file uploaded from this computer into it --}}
    <dialog id="reLibModal" class="mr-dialog re-lib-dialog" aria-labelledby="reLibTitle">
        <div class="re-lib">
            <div class="re-lib-head">
                <span class="re-lib-ico"><x-lucide-library class="size-5" /></span>
                <div class="re-lib-titles">
                    <h2 id="reLibTitle">Choose a picture</h2>
                    <p id="reLibSub">From your library, or upload one from this computer (it is saved in your library).</p>
                </div>
                <button type="button" class="re-btn" id="reLibClose" aria-label="Close"><x-lucide-x class="mr-ico" /></button>
            </div>
            <div class="re-lib-tools">
                <label class="btn btn-primary btn-sm" for="reLibFile" id="reLibUpload"><x-lucide-upload class="size-4" /> Upload from this computer</label>
                <input type="file" id="reLibFile" class="d-none" accept="image/*">
                <span class="re-lib-progress" id="reLibProgress" role="status"></span>
            </div>
            <div class="re-lib-grid" id="reLibGrid"></div>
        </div>
    </dialog>

    @include('recordings.partials.icons', ['icons' => $icons])
    <x-ui.toasts />
    <x-ui.confirm />

    <script>window.MEET_EDIT = @json($config);</script>
    <script src="{{ MediaStorage::versioned('studio-app/js/studio-core.js') }}"></script>
    <script src="{{ MediaStorage::versioned('meet-app/js/meet-recording-edit.js') }}"></script>
</body>
</html>
