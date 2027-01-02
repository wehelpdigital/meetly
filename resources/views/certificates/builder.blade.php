{{-- The certificate builder (CertificatesController@edit): the page at its true shape, with everything on it to drag,
     resize and turn; Add (text with merge fields, pictures, the logo, signatures, seals, shapes and lines), Page (paper,
     which way, background, frame, colours, font) and Selected (the settings of what is picked). Saves as JSON
     (certificates.designs.update), which the server makes safe (Certificates::normalize). The drawing here mirrors
     Certificates::sheet(), so what you see is what prints. --}}
<x-layouts.app :title="'Certificate builder · ' . $design->name" fill>
    <x-slot:head>
        @include('certificates.partials.assets')
        <style>
            .cert-builder .cert-el { cursor: move; touch-action: none; user-select: none; -webkit-user-select: none; }
            .cert-builder .cert-el.is-locked { cursor: default; }
            .cert-builder .cert-el img { -webkit-user-drag: none; user-select: none; pointer-events: none; }
            .cert-builder .cert-el:hover { outline: 1px dashed rgb(179 88 0 / 0.6); outline-offset: 0; }
            .cert-builder .cert-ph { position: absolute; inset: 0; display: grid; place-items: center; border: 1px dashed rgb(107 114 128 / 0.7); border-radius: 4px; background: rgb(243 244 246 / 0.6); color: #6b7280; font: 600 11px/1.2 'Plus Jakarta Sans', system-ui, sans-serif; text-align: center; padding: 2px; }
            .cert-handle { position: absolute; width: 12px; height: 12px; margin: -6px 0 0 -6px; border-radius: 3px; background: #fff; border: 2px solid #b35800; pointer-events: auto; touch-action: none; }
            @media (pointer: coarse) { .cert-handle { width: 20px; height: 20px; margin: -10px 0 0 -10px; } }
        </style>
    </x-slot:head>

    <div x-data="certBuilder(@js($config))" x-on:keydown.window="key($event)" x-on:beforeunload.window="leaving($event)" class="cert-builder flex min-h-0 flex-1 flex-col gap-3 px-4 pt-3 pb-3 sm:px-6 sm:pt-5 sm:pb-5 lg:gap-4 lg:px-8 lg:pt-8 lg:pb-8 short:lg:pt-6 short:lg:pb-6" data-builder>
        {{-- The bar on top: back, its name, undo, preview, save (one row on a phone: the words go, the icons stay) --}}
        <div class="flex shrink-0 items-center gap-1 sm:flex-wrap sm:gap-2">
            <a href="{{ route('certificates.index') }}" class="btn btn-ghost btn-sm max-sm:px-2" aria-label="Certificates"><x-lucide-arrow-left class="size-4" /><span class="max-sm:hidden">Certificates</span></a>
            <div class="min-w-0 flex-1">
                <label for="designName" class="sr-only">Name of this design</label>
                <input id="designName" type="text" x-model="name" maxlength="80" class="w-full max-w-md rounded-xl border-0 bg-transparent px-2 py-1.5 text-base font-extrabold text-ink-900 sm:text-lg ring-1 ring-transparent hover:ring-ink-200 focus:bg-white focus:ring-2 focus:ring-brand-500 focus:outline-none" data-design-name>
            </div>
            <span class="text-xs font-semibold max-sm:hidden" :class="isDirty() ? 'text-amber-700' : 'text-ink-500'" x-text="saving ? 'Saving…' : (isDirty() ? 'Not saved yet' : 'All saved')" data-save-state></span>
            <button type="button" class="btn btn-ghost btn-sm max-sm:px-2" x-on:click="undo()" :disabled="!history.length" title="Undo (Ctrl+Z)"><x-lucide-undo-2 class="size-4" /><span class="sr-only">Undo</span></button>
            <button type="button" class="btn btn-ghost btn-sm max-sm:px-2" x-on:click="redo()" :disabled="!future.length" title="Redo (Ctrl+Y)"><x-lucide-redo-2 class="size-4" /><span class="sr-only">Redo</span></button>
            <button type="button" class="btn btn-light btn-sm max-sm:px-2.5" x-on:click="preview()" aria-label="Preview and print"><x-lucide-printer class="size-4" /><span class="max-sm:hidden">Preview &amp; print</span></button>
            {{-- on a phone the "Not saved yet" line has no room: a dot on Save says it --}}
            <button type="button" class="btn btn-primary btn-sm relative" x-on:click="save()" :disabled="saving" data-save><x-lucide-save class="size-4" /> Save<span class="absolute -top-1 -right-1 size-2.5 rounded-full bg-amber-500 ring-2 ring-cream sm:hidden" x-show="isDirty() && !saving" x-cloak></span></button>
        </div>

        {{-- One screen at every size: a computer has the page beside the panel, a phone or tablet the page over it.
             The stage is as big as its share and the page as big as the stage (fit); the panel scrolls inside. --}}
        <div class="grid min-h-0 flex-1 grid-rows-[minmax(0,1.3fr)_minmax(0,1fr)] gap-3 lg:grid-cols-[minmax(0,1fr)_21rem] lg:grid-rows-1 lg:gap-4">
            {{-- The page --}}
            <div class="flex min-h-0 min-w-0 flex-col">
                <div class="mb-2 flex shrink-0 flex-wrap items-center gap-2 text-xs font-semibold text-ink-600">
                    <span class="rounded-lg bg-white px-2 py-1 ring-1 ring-ink-200 max-sm:hidden" x-text="paperLabel()" data-paper-label></span>
                    <span class="flex-1 max-sm:hidden"></span>
                    <label class="inline-flex cursor-pointer items-center gap-1.5"><input type="checkbox" class="checkbox" x-model="showSample"> <span class="sm:hidden">Sample</span><span class="max-sm:hidden">Show sample details</span></label>
                    <label class="inline-flex cursor-pointer items-center gap-1.5"><input type="checkbox" class="checkbox" x-model="showMargin"> Print edge</label>
                    <span class="inline-flex items-center rounded-lg bg-white ring-1 ring-ink-200 max-sm:ml-auto">
                        <button type="button" class="px-2 py-1 hover:bg-ink-50" x-on:click="zoomBy(-0.15)" title="Smaller"><x-lucide-zoom-out class="size-4" /><span class="sr-only">Smaller</span></button>
                        <button type="button" class="border-x border-ink-200 px-2 py-1 hover:bg-ink-50" x-on:click="zoom = 1; fit()" x-text="Math.round(zoom * 100) + '%'" title="Fit the page"></button>
                        <button type="button" class="px-2 py-1 hover:bg-ink-50" x-on:click="zoomBy(0.15)" title="Bigger"><x-lucide-zoom-in class="size-4" /><span class="sr-only">Bigger</span></button>
                    </span>
                </div>
                <div class="flex min-h-0 flex-1 overflow-auto rounded-3xl bg-ink-200/70 p-3 ring-1 ring-ink-200 sm:p-6 lg:p-8 short:lg:p-5" x-ref="stage" x-on:pointerdown.self="select(null)">
                    <div class="relative m-auto shrink-0" :style="'width:' + boxWidth + 'px'" x-on:pointerdown.self="select(null)">
                        <div class="cert-box shadow-xl">
                            <div class="cert-sheet cert-scaled" x-ref="sheet" :style="pageStyle()" x-on:pointerdown.self="select(null)" data-cert-sheet>
                                <div class="cert-frame" aria-hidden="true" x-html="frameHtml(page.frame)"></div>
                                <template x-for="el in page.elements" :key="el.id">
                                    <div class="cert-el" :class="['cert-' + kind(el), el.lock ? 'is-locked' : '']" :style="elStyle(el)" :data-size="el.t === 'text' ? pt(el.size) : null"
                                        :data-el="el.t" x-html="elHtml(el)" x-on:pointerdown="startMove($event, el)" x-on:dblclick="editText(el)"></div>
                                </template>
                            </div>
                        </div>
                        {{-- On top of the page: the print edge, the middle guides and the picked thing's handles --}}
                        <div class="pointer-events-none absolute inset-0">
                            <div x-show="showMargin" class="absolute border border-dashed border-sky-500/60" :style="marginStyle()"></div>
                            <div x-show="guideV" class="absolute inset-y-0 left-1/2 w-px bg-pink-500"></div>
                            <div x-show="guideH" class="absolute inset-x-0 top-1/2 h-px bg-pink-500"></div>
                            <template x-if="sel">
                                <div class="absolute outline-2 outline-brand-600" :style="boxStyle(sel)" data-selection>
                                    <template x-if="!sel.lock">
                                        <div>
                                            <template x-for="hd in handles" :key="hd.d">
                                                <span class="cert-handle" :style="'left:' + hd.x + '%;top:' + hd.y + '%;cursor:' + hd.c" x-on:pointerdown.stop.prevent="startResize($event, hd.d)"></span>
                                            </template>
                                        </div>
                                    </template>
                                    <template x-if="sel.lock">
                                        <span class="absolute -top-3 -right-3 grid size-6 place-items-center rounded-full bg-brand-600 text-white shadow"><x-lucide-lock class="size-3.5" /></span>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
                <p class="mt-2 shrink-0 text-xs text-ink-500 lg:hidden">Drag things to move them, and the corners to resize.</p>
                <p class="mt-2 shrink-0 text-xs text-ink-500 max-lg:hidden">Drag things to move them, and the corners to resize. Arrow keys move the picked one by 1 mm (with Shift, 5 mm). Words in curly brackets, like <code class="rounded bg-ink-100 px-1">{name}</code>, are filled in for each person. The dashed blue line is about where many printers stop printing: keep words inside it.</p>
            </div>

            {{-- The panel --}}
            <div class="min-h-0 min-w-0">
                <div class="card flex max-h-full min-h-0 flex-col overflow-hidden p-0">
                    <div class="grid shrink-0 grid-cols-3 border-b border-ink-100 text-sm font-semibold" role="tablist">
                        <template x-for="t in [['add', 'Add'], ['page', 'Page'], ['sel', 'Selected']]" :key="t[0]">
                            <button type="button" role="tab" class="px-3 py-3 transition max-lg:py-2.5" :aria-selected="tab === t[0]" :class="tab === t[0] ? 'bg-brand-50 text-brand-700 shadow-[inset_0_-2px_0] shadow-brand-600' : 'text-ink-600 hover:bg-ink-50'"
                                :disabled="t[0] === 'sel' && !sel" x-on:click="tab = t[0]" x-text="t[1]" :data-tab="t[0]"></button>
                        </template>
                    </div>
                    <div class="relative min-h-0 space-y-5 overflow-y-auto overscroll-contain p-4">
                        {{-- Add --}}
                        <div x-show="tab === 'add'" class="space-y-5">
                            <div>
                                <p class="mb-2 text-xs font-bold tracking-wide text-ink-500 uppercase">Words</p>
                                <div class="grid grid-cols-2 gap-2">
                                    <button type="button" class="btn btn-light btn-sm justify-start" x-on:click="add('text')" data-add="text"><x-lucide-type class="size-4" /> Text</button>
                                    <button type="button" class="btn btn-light btn-sm justify-start" x-on:click="add('text', { tx: '{name}', size: 40, font: 'greatvibes', h: 0.13, w: 0.7, x: 0.15 })" data-add="name"><x-lucide-user class="size-4" /> Their name</button>
                                    <button type="button" class="btn btn-light btn-sm justify-start" x-on:click="add('text', { tx: '{event}', size: 16, weight: 700 })"><x-lucide-presentation class="size-4" /> Meeting name</button>
                                    <button type="button" class="btn btn-light btn-sm justify-start" x-on:click="add('text', { tx: '{date}', size: 12 })"><x-lucide-calendar-days class="size-4" /> Date</button>
                                    <button type="button" class="btn btn-light btn-sm col-span-2 justify-start" x-on:click="add('text', { tx: 'Certificate {code} · Check it at {link}', size: 7, y: 0.92, h: 0.03, w: 0.8, x: 0.1, color: '#6b7280' })"><x-lucide-badge-check class="size-4" /> Code to check it is real</button>
                                </div>
                            </div>
                            <div>
                                <p class="mb-2 text-xs font-bold tracking-wide text-ink-500 uppercase">Pictures</p>
                                <div class="grid grid-cols-2 gap-2">
                                    <label class="btn btn-light btn-sm cursor-pointer justify-start"><x-lucide-image-plus class="size-4" /> Picture<input type="file" accept="image/png,image/jpeg,image/webp" class="sr-only" x-on:change="addPicture($event)"></label>
                                    <button type="button" class="btn btn-light btn-sm justify-start" x-on:click="add('logo')"><x-lucide-sticker class="size-4" /> Your logo</button>
                                    <button type="button" class="btn btn-light btn-sm justify-start" x-on:click="add('signature')" data-add="signature"><x-lucide-signature class="size-4" /> Signature</button>
                                    <button type="button" class="btn btn-light btn-sm justify-start" x-on:click="add('seal')" data-add="seal"><x-lucide-award class="size-4" /> Seal</button>
                                </div>
                                <p class="mt-2 text-xs text-ink-500" x-show="!cfg.logoUrl">No logo yet: add one in <a :href="cfg.routes.brand" class="font-semibold text-brand-700 underline">Settings › Brand</a>.</p>
                            </div>
                            <div>
                                <p class="mb-2 text-xs font-bold tracking-wide text-ink-500 uppercase">Shapes</p>
                                <div class="grid grid-cols-3 gap-2">
                                    <button type="button" class="btn btn-light btn-sm" x-on:click="add('shape', { shape: 'rect' })" title="Box"><x-lucide-square class="size-4" /> Box</button>
                                    <button type="button" class="btn btn-light btn-sm" x-on:click="add('shape', { shape: 'circle', w: 0.12, h: 0.12 * w / h })" title="Circle"><x-lucide-circle class="size-4" /> Circle</button>
                                    <button type="button" class="btn btn-light btn-sm" x-on:click="add('line')" title="Line" data-add="line"><x-lucide-minus class="size-4" /> Line</button>
                                </div>
                            </div>
                            <div>
                                <p class="mb-2 text-xs font-bold tracking-wide text-ink-500 uppercase">On the page <span class="font-semibold normal-case" x-text="'(' + page.elements.length + ' of ' + cfg.maxElements + ')'"></span></p>
                                <ul class="space-y-1">
                                    <template x-for="el in [...page.elements].reverse()" :key="'l' + el.id">
                                        <li>
                                            <button type="button" class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-left text-sm transition" :class="sel && sel.id === el.id ? 'bg-brand-50 text-brand-800' : 'text-ink-700 hover:bg-ink-50'" x-on:click="select(el)">
                                                <span class="w-16 shrink-0 text-xs font-semibold text-ink-500" x-text="typeLabel(el)"></span>
                                                <span class="min-w-0 flex-1 truncate" x-text="layerLabel(el)"></span>
                                                <template x-if="el.lock"><x-lucide-lock class="size-3.5 text-ink-400" /></template>
                                            </button>
                                        </li>
                                    </template>
                                </ul>
                            </div>
                        </div>

                        {{-- Page --}}
                        <div x-show="tab === 'page'" class="space-y-5" x-cloak>
                            <div>
                                <label for="pagePaper" class="field-label">Paper</label>
                                <select id="pagePaper" class="field" :value="paper" x-on:change="setPaper($event.target.value)" data-paper>
                                    <template x-for="p in cfg.papers" :key="p.key">
                                        <option :value="p.key" x-text="p.label" :selected="p.key === paper"></option>
                                    </template>
                                </select>
                            </div>
                            <div x-show="paper !== 'custom'">
                                <span class="field-label">Which way</span>
                                <div class="grid grid-cols-2 gap-2">
                                    <button type="button" class="btn btn-sm" :class="orientation === 'landscape' ? 'btn-primary' : 'btn-light'" x-on:click="setOrientation('landscape')"><x-lucide-rectangle-horizontal class="size-4" /> Lying down</button>
                                    <button type="button" class="btn btn-sm" :class="orientation === 'portrait' ? 'btn-primary' : 'btn-light'" x-on:click="setOrientation('portrait')"><x-lucide-rectangle-vertical class="size-4" /> Standing up</button>
                                </div>
                            </div>
                            <div x-show="paper === 'custom'" class="grid grid-cols-3 gap-2">
                                <div>
                                    <label for="customW" class="field-label">Width</label>
                                    <input id="customW" type="number" class="field" :step="unit === 'in' ? 0.1 : 1" :value="inUnit(w)" x-on:change="setCustom('w', $event.target.value)">
                                </div>
                                <div>
                                    <label for="customH" class="field-label">Height</label>
                                    <input id="customH" type="number" class="field" :step="unit === 'in' ? 0.1 : 1" :value="inUnit(h)" x-on:change="setCustom('h', $event.target.value)">
                                </div>
                                <div>
                                    <label for="customUnit" class="field-label">In</label>
                                    <select id="customUnit" class="field" x-model="unit"><option value="mm">mm</option><option value="in">inches</option></select>
                                </div>
                                <p class="col-span-3 text-xs text-ink-500">From 50 mm (2 in) to 600 mm (23.6 in) each way.</p>
                            </div>
                            <p class="text-xs text-ink-500">Changing the paper keeps everything in the same place on the page and resizes the words to match. Move things if they look squeezed.</p>

                            <div>
                                <span class="field-label">Colours</span>
                                <div class="grid grid-cols-4 gap-2 text-center text-[11px] font-semibold text-ink-600">
                                    <label class="space-y-1"><input type="color" class="h-9 w-full cursor-pointer rounded-lg ring-1 ring-ink-200" x-model="page.bg"><span class="block">Paper</span></label>
                                    <label class="space-y-1"><input type="color" class="h-9 w-full cursor-pointer rounded-lg ring-1 ring-ink-200" x-model="page.c1"><span class="block">Main</span></label>
                                    <label class="space-y-1"><input type="color" class="h-9 w-full cursor-pointer rounded-lg ring-1 ring-ink-200" x-model="page.c2"><span class="block">Accent</span></label>
                                    <label class="space-y-1"><input type="color" class="h-9 w-full cursor-pointer rounded-lg ring-1 ring-ink-200" x-model="page.c3"><span class="block">Soft</span></label>
                                </div>
                                <p class="mt-2 text-xs text-ink-500">The frame and the seals use these. Or pick a set:</p>
                                <div class="mt-2 flex flex-wrap gap-2">
                                    <template x-for="pal in palettes" :key="pal.name">
                                        <button type="button" class="flex overflow-hidden rounded-full ring-1 ring-ink-200 transition hover:ring-brand-400" :title="pal.name" x-on:click="usePalette(pal)">
                                            <span class="size-5" :style="'background:' + pal.bg"></span><span class="size-5" :style="'background:' + pal.c1"></span><span class="size-5" :style="'background:' + pal.c2"></span>
                                        </button>
                                    </template>
                                </div>
                            </div>

                            <div>
                                <span class="field-label">Frame</span>
                                <div class="grid grid-cols-3 gap-2">
                                    <template x-for="f in cfg.frames" :key="f.key">
                                        <button type="button" class="rounded-xl p-1.5 text-[11px] font-semibold text-ink-600 ring-2 transition" :class="page.frame === f.key ? 'ring-brand-500 bg-brand-50' : 'ring-transparent hover:bg-ink-50'" x-on:click="page.frame = f.key" :data-frame="f.key">
                                            <span class="cert-box block overflow-hidden rounded-sm ring-1 ring-ink-200">
                                                <span class="cert-sheet cert-scaled block" :style="thumbStyle()"><span class="cert-frame" x-html="f.html"></span></span>
                                            </span>
                                            <span class="mt-1 block truncate" x-text="f.label"></span>
                                        </button>
                                    </template>
                                </div>
                            </div>

                            <div>
                                <span class="field-label">Background picture</span>
                                <div class="flex flex-wrap items-center gap-2">
                                    <label class="btn btn-light btn-sm cursor-pointer"><x-lucide-upload class="size-4" /> <span x-text="page.bgImage ? 'Change' : 'Add a picture'"></span><input type="file" accept="image/png,image/jpeg,image/webp" class="sr-only" x-on:change="pickBackground($event)"></label>
                                    <button type="button" class="btn btn-ghost btn-sm text-red-600" x-show="page.bgImage" x-on:click="page.bgImage = null"><x-lucide-x class="size-4" /> Remove</button>
                                </div>
                                <div x-show="page.bgImage" class="mt-3">
                                    <label class="flex items-center justify-between text-xs font-semibold text-ink-600"><span>Fade it, so the words stand out</span><span x-text="Math.round(page.bgDim * 100) + '%'"></span></label>
                                    <input type="range" min="0" max="0.9" step="0.05" class="w-full accent-brand-600" x-model.number="page.bgDim">
                                </div>
                            </div>

                            <div>
                                <label for="pageFont" class="field-label">Font for new text</label>
                                <select id="pageFont" class="field" x-model="page.font">
                                    <template x-for="f in cfg.fonts" :key="f.key"><option :value="f.key" x-text="f.label" :style="'font-family:' + f.css" :selected="f.key === page.font"></option></template>
                                </select>
                            </div>
                        </div>

                        {{-- Selected --}}
                        <div x-show="tab === 'sel'" x-cloak>
                            <template x-if="sel">
                                <div class="space-y-5" data-selected-panel>
                                    <div class="flex items-center gap-2">
                                        <p class="min-w-0 flex-1 truncate text-sm font-bold text-ink-900" x-text="typeLabel(sel)"></p>
                                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="toggleLock()" :title="sel.lock ? 'Unlock' : 'Lock it in place'">
                                            <template x-if="sel.lock"><x-lucide-lock class="size-4" /></template>
                                            <template x-if="!sel.lock"><x-lucide-lock-open class="size-4" /></template>
                                        </button>
                                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="duplicate()" title="Copy (Ctrl+D)"><x-lucide-copy-plus class="size-4" /></button>
                                        <button type="button" class="btn btn-ghost btn-sm text-red-600" x-on:click="remove()" title="Delete (Del)" data-remove><x-lucide-trash-2 class="size-4" /></button>
                                    </div>

                                    {{-- Text --}}
                                    <template x-if="sel.t === 'text'">
                                        <div class="space-y-4">
                                            <div>
                                                <label for="selText" class="field-label">Words</label>
                                                <textarea id="selText" x-ref="tx" rows="3" class="field" x-model="sel.tx" maxlength="500" data-sel-text></textarea>
                                                <p class="mt-2 text-xs text-ink-500">Tap to put in what changes for each person:</p>
                                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                                    <template x-for="[k, label] in Object.entries(cfg.fields)" :key="k">
                                                        <button type="button" class="rounded-full bg-brand-50 px-2 py-0.5 text-xs font-semibold text-brand-700 ring-1 ring-brand-100 hover:bg-brand-100" :title="label" x-on:click="insertField(k)" x-text="'{' + k + '}'"></button>
                                                    </template>
                                                </div>
                                            </div>
                                            <div class="grid grid-cols-[1fr_5.5rem] gap-2">
                                                <div>
                                                    <label for="selFont" class="field-label">Font</label>
                                                    <select id="selFont" class="field" x-model="sel.font">
                                                        <template x-for="f in cfg.fonts" :key="f.key"><option :value="f.key" x-text="f.label" :style="'font-family:' + f.css" :selected="f.key === sel.font"></option></template>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label for="selSize" class="field-label">Size (pt)</label>
                                                    <input id="selSize" type="number" min="4" max="160" step="0.5" class="field" x-model.number="sel.size">
                                                </div>
                                            </div>
                                            <div class="flex flex-wrap items-center gap-2">
                                                <input type="color" class="h-9 w-12 cursor-pointer rounded-lg ring-1 ring-ink-200" x-model="sel.color" title="Colour">
                                                <select class="field w-auto" x-model.number="sel.weight" title="Thickness">
                                                    <option value="400">Normal</option><option value="600">Semi-bold</option><option value="700">Bold</option><option value="800">Extra bold</option>
                                                </select>
                                                <button type="button" class="btn btn-sm" :class="sel.italic ? 'btn-primary' : 'btn-light'" x-on:click="sel.italic = !sel.italic" title="Italic"><x-lucide-italic class="size-4" /></button>
                                                <button type="button" class="btn btn-sm" :class="sel.upper ? 'btn-primary' : 'btn-light'" x-on:click="sel.upper = !sel.upper" title="ALL CAPITALS"><x-lucide-case-upper class="size-4" /></button>
                                            </div>
                                            <div class="inline-flex overflow-hidden rounded-xl ring-1 ring-ink-200">
                                                <template x-for="[a, icon] in [['l', 'left'], ['c', 'center'], ['r', 'right']]" :key="a">
                                                    <button type="button" class="px-3 py-2" :class="sel.align === a ? 'bg-brand-600 text-white' : 'bg-white text-ink-700 hover:bg-ink-50'" x-on:click="sel.align = a" :title="'Align ' + icon">
                                                        <span x-show="a === 'l'"><x-lucide-align-left class="size-4" /></span>
                                                        <span x-show="a === 'c'"><x-lucide-align-center class="size-4" /></span>
                                                        <span x-show="a === 'r'"><x-lucide-align-right class="size-4" /></span>
                                                    </button>
                                                </template>
                                            </div>
                                            <div class="grid grid-cols-2 gap-3">
                                                <label class="block text-xs font-semibold text-ink-600">Letter spacing<input type="range" min="-0.1" max="1" step="0.01" class="w-full accent-brand-600" x-model.number="sel.ls"></label>
                                                <label class="block text-xs font-semibold text-ink-600">Line spacing<input type="range" min="0.8" max="3" step="0.05" class="w-full accent-brand-600" x-model.number="sel.lh"></label>
                                            </div>
                                            <p class="text-xs text-ink-500">Long words get smaller by themselves to fit the box.</p>
                                        </div>
                                    </template>

                                    {{-- Picture --}}
                                    <template x-if="sel.t === 'image'">
                                        <div class="space-y-4">
                                            <label class="btn btn-light btn-sm cursor-pointer"><x-lucide-upload class="size-4" /> <span x-text="sel.src ? 'Change the picture' : 'Add a picture'"></span><input type="file" accept="image/png,image/jpeg,image/webp" class="sr-only" x-on:change="pickInto($event, 'src')"></label>
                                            <div class="grid grid-cols-2 gap-2">
                                                <button type="button" class="btn btn-sm" :class="sel.fit === 'contain' ? 'btn-primary' : 'btn-light'" x-on:click="sel.fit = 'contain'">Show all of it</button>
                                                <button type="button" class="btn btn-sm" :class="sel.fit === 'cover' ? 'btn-primary' : 'btn-light'" x-on:click="sel.fit = 'cover'">Fill the box</button>
                                            </div>
                                            <label class="block text-xs font-semibold text-ink-600">Round corners (<span x-text="sel.rad"></span> mm)<input type="range" min="0" max="50" step="0.5" class="w-full accent-brand-600" x-model.number="sel.rad"></label>
                                            <label class="block text-xs font-semibold text-ink-600">See-through (<span x-text="Math.round((1 - sel.op) * 100) + '%'"></span>)<input type="range" min="0.05" max="1" step="0.05" class="w-full accent-brand-600" x-model.number="sel.op"></label>
                                        </div>
                                    </template>

                                    {{-- Logo --}}
                                    <template x-if="sel.t === 'logo'">
                                        <div class="space-y-4">
                                            <p class="text-sm text-ink-600">Your brand logo. <a :href="cfg.routes.brand" class="font-semibold text-brand-700 underline" x-text="cfg.logoUrl ? 'Change it in Settings › Brand' : 'Add one in Settings › Brand'"></a></p>
                                            <label class="block text-xs font-semibold text-ink-600">See-through (<span x-text="Math.round((1 - sel.op) * 100) + '%'"></span>)<input type="range" min="0.05" max="1" step="0.05" class="w-full accent-brand-600" x-model.number="sel.op"></label>
                                        </div>
                                    </template>

                                    {{-- Signature --}}
                                    <template x-if="sel.t === 'signature'">
                                        <div class="space-y-4">
                                            <div>
                                                <span class="field-label">Signature picture</span>
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <label class="btn btn-light btn-sm cursor-pointer"><x-lucide-upload class="size-4" /> <span x-text="sel.src ? 'Change' : 'Add'"></span><input type="file" accept="image/png,image/jpeg,image/webp" class="sr-only" x-on:change="pickInto($event, 'src')"></label>
                                                    <button type="button" class="btn btn-ghost btn-sm text-red-600" x-show="sel.src" x-on:click="sel.src = null"><x-lucide-x class="size-4" /> Remove</button>
                                                </div>
                                                <p class="mt-1.5 text-xs text-ink-500">Sign on white paper and take a clear photo, or use a PNG with no background. You can leave it empty and sign on paper.</p>
                                            </div>
                                            <div>
                                                <label for="sigName" class="field-label">Name under the line</label>
                                                <input id="sigName" class="field" x-model="sel.name" maxlength="80" placeholder="e.g. {host} or Maria Santos">
                                            </div>
                                            <div>
                                                <label for="sigRole" class="field-label">Under the name</label>
                                                <input id="sigRole" class="field" x-model="sel.role" maxlength="80" placeholder="e.g. Speaker, Principal">
                                            </div>
                                            <div class="grid grid-cols-[1fr_5.5rem] gap-2">
                                                <div>
                                                    <label for="sigFont" class="field-label">Font</label>
                                                    <select id="sigFont" class="field" x-model="sel.font">
                                                        <template x-for="f in cfg.fonts" :key="f.key"><option :value="f.key" x-text="f.label" :selected="f.key === sel.font"></option></template>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label for="sigSize" class="field-label">Size (pt)</label>
                                                    <input id="sigSize" type="number" min="5" max="40" step="0.5" class="field" x-model.number="sel.size">
                                                </div>
                                            </div>
                                            <div class="flex gap-4 text-xs font-semibold text-ink-600">
                                                <label class="flex items-center gap-2"><input type="color" class="h-8 w-10 cursor-pointer rounded ring-1 ring-ink-200" x-model="sel.color"> Words</label>
                                                <label class="flex items-center gap-2"><input type="color" class="h-8 w-10 cursor-pointer rounded ring-1 ring-ink-200" x-model="sel.line"> Line</label>
                                            </div>
                                        </div>
                                    </template>

                                    {{-- Seal --}}
                                    <template x-if="sel.t === 'seal'">
                                        <div class="space-y-4">
                                            <div class="grid grid-cols-3 gap-2" :style="'--bg:' + page.bg + ';--c1:' + page.c1 + ';--c2:' + page.c2 + ';--c3:' + page.c3">
                                                <template x-for="s in cfg.seals" :key="s.key">
                                                    <button type="button" class="rounded-xl p-2 text-[11px] font-semibold text-ink-600 ring-2" :class="sel.style === s.key ? 'ring-brand-500 bg-brand-50' : 'ring-transparent hover:bg-ink-50'" x-on:click="setSeal(s.key)">
                                                        <span class="relative mx-auto block size-12" x-html="s.html"></span>
                                                        <span class="mt-1 block" x-text="s.label"></span>
                                                    </button>
                                                </template>
                                            </div>
                                            <p class="text-xs text-ink-500">Seals use the page’s colours (Page › Colours).</p>
                                            <div>
                                                <label for="sealText" class="field-label">Words on it (optional)</label>
                                                <input id="sealText" class="field" x-model="sel.tx" maxlength="40" placeholder="e.g. {year} or Well done!">
                                            </div>
                                            <div class="grid grid-cols-[1fr_5.5rem] gap-2">
                                                <div>
                                                    <label for="sealFont" class="field-label">Font</label>
                                                    <select id="sealFont" class="field" x-model="sel.font">
                                                        <template x-for="f in cfg.fonts" :key="f.key"><option :value="f.key" x-text="f.label" :selected="f.key === sel.font"></option></template>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label for="sealSize" class="field-label">Size (pt)</label>
                                                    <input id="sealSize" type="number" min="4" max="40" step="0.5" class="field" x-model.number="sel.size">
                                                </div>
                                            </div>
                                            <label class="flex items-center gap-2 text-xs font-semibold text-ink-600"><input type="color" class="h-8 w-10 cursor-pointer rounded ring-1 ring-ink-200" x-model="sel.color"> Colour of the words</label>
                                        </div>
                                    </template>

                                    {{-- Shape --}}
                                    <template x-if="sel.t === 'shape'">
                                        <div class="space-y-4">
                                            <div class="grid grid-cols-3 gap-2">
                                                <template x-for="[s, label] in [['rect', 'Box'], ['circle', 'Circle'], ['pill', 'Pill']]" :key="s">
                                                    <button type="button" class="btn btn-sm" :class="sel.shape === s ? 'btn-primary' : 'btn-light'" x-on:click="sel.shape = s" x-text="label"></button>
                                                </template>
                                            </div>
                                            <div class="flex flex-wrap items-center gap-3 text-xs font-semibold text-ink-600">
                                                <label class="flex items-center gap-2"><input type="checkbox" class="checkbox" :checked="sel.fill !== 'none'" x-on:change="sel.fill = $event.target.checked ? page.c3 : 'none'"> Fill</label>
                                                <input type="color" class="h-8 w-10 cursor-pointer rounded ring-1 ring-ink-200" x-show="sel.fill !== 'none'" x-model="sel.fill">
                                                <label class="flex items-center gap-2"><input type="checkbox" class="checkbox" :checked="sel.stroke !== 'none'" x-on:change="sel.stroke = $event.target.checked ? page.c1 : 'none'; if ($event.target.checked && !sel.sw) sel.sw = 0.5"> Border</label>
                                                <input type="color" class="h-8 w-10 cursor-pointer rounded ring-1 ring-ink-200" x-show="sel.stroke !== 'none'" x-model="sel.stroke">
                                            </div>
                                            <label x-show="sel.stroke !== 'none'" class="block text-xs font-semibold text-ink-600">Border thickness (<span x-text="sel.sw"></span> mm)<input type="range" min="0.1" max="10" step="0.1" class="w-full accent-brand-600" x-model.number="sel.sw"></label>
                                            <label x-show="sel.shape === 'rect'" class="block text-xs font-semibold text-ink-600">Round corners (<span x-text="sel.rad"></span> mm)<input type="range" min="0" max="50" step="0.5" class="w-full accent-brand-600" x-model.number="sel.rad"></label>
                                            <label class="block text-xs font-semibold text-ink-600">See-through (<span x-text="Math.round((1 - sel.op) * 100) + '%'"></span>)<input type="range" min="0.05" max="1" step="0.05" class="w-full accent-brand-600" x-model.number="sel.op"></label>
                                        </div>
                                    </template>

                                    {{-- Line --}}
                                    <template x-if="sel.t === 'line'">
                                        <div class="space-y-4">
                                            <div class="flex items-center gap-3">
                                                <input type="color" class="h-9 w-12 cursor-pointer rounded-lg ring-1 ring-ink-200" x-model="sel.color" title="Colour">
                                                <select class="field" x-model="sel.style"><option value="solid">Solid</option><option value="dashed">Dashes</option><option value="dotted">Dots</option></select>
                                            </div>
                                            <label class="block text-xs font-semibold text-ink-600">Thickness (<span x-text="sel.sw"></span> mm)<input type="range" min="0.1" max="10" step="0.1" class="w-full accent-brand-600" x-model.number="sel.sw"></label>
                                        </div>
                                    </template>

                                    {{-- Where it is, for everything --}}
                                    <div class="space-y-3 border-t border-ink-100 pt-4">
                                        <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">Place and size (mm)</p>
                                        <div class="grid grid-cols-4 gap-2">
                                            <template x-for="[k, label] in [['x', 'Left'], ['y', 'Top'], ['w', 'Width'], ['h', 'Height']]" :key="k">
                                                <label class="block text-[11px] font-semibold text-ink-600"><span x-text="label"></span>
                                                    <input type="number" step="0.5" class="field px-2 py-1.5" :value="mmOf(k)" x-on:change="setMm(k, $event.target.value)">
                                                </label>
                                            </template>
                                        </div>
                                        <div class="flex flex-wrap gap-1.5">
                                            <button type="button" class="btn btn-light btn-sm" x-on:click="center('x')" title="Middle, left to right">Centre ↔</button>
                                            <button type="button" class="btn btn-light btn-sm" x-on:click="center('y')" title="Middle, top to bottom">Centre ↕</button>
                                            <button type="button" class="btn btn-light btn-sm" x-on:click="order(1)" title="Bring forward"><x-lucide-bring-to-front class="size-4" /></button>
                                            <button type="button" class="btn btn-light btn-sm" x-on:click="order(-1)" title="Send back"><x-lucide-send-to-back class="size-4" /></button>
                                        </div>
                                        <label class="block text-xs font-semibold text-ink-600">Turn (<span x-text="sel.rot + '°'"></span>)<input type="range" min="-180" max="180" step="1" class="w-full accent-brand-600" x-model.number="sel.rot"></label>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <x-slot:scripts>
        <script>
            window.certBuilder = (cfg) => ({
                cfg,
                name: cfg.name,
                paper: cfg.paper,
                orientation: cfg.orientation,
                w: Number(cfg.w),
                h: Number(cfg.h),
                page: cfg.page,
                unit: 'mm',
                tab: 'add',
                selId: null,
                showSample: true,
                showMargin: true,
                zoom: 1,
                boxWidth: 600,
                guideV: false,
                guideH: false,
                saving: false,
                history: [],
                future: [],
                lastSnap: '',
                savedSnap: '',
                savedName: cfg.name,
                urls: {},
                drag: null,
                fonts: Object.fromEntries(cfg.fonts.map((f) => [f.key, f])),
                frames: Object.fromEntries(cfg.frames.map((f) => [f.key, f])),
                seals: Object.fromEntries(cfg.seals.map((s) => [s.key, s])),
                handles: [
                    { d: 'nw', x: 0, y: 0, c: 'nwse-resize' }, { d: 'n', x: 50, y: 0, c: 'ns-resize' }, { d: 'ne', x: 100, y: 0, c: 'nesw-resize' },
                    { d: 'e', x: 100, y: 50, c: 'ew-resize' }, { d: 'se', x: 100, y: 100, c: 'nwse-resize' }, { d: 's', x: 50, y: 100, c: 'ns-resize' },
                    { d: 'sw', x: 0, y: 100, c: 'nesw-resize' }, { d: 'w', x: 0, y: 50, c: 'ew-resize' },
                ],
                palettes: [
                    { name: 'Navy and gold', bg: '#fffdf6', c1: '#1f2a44', c2: '#c9a227', c3: '#f6efd9' },
                    { name: 'Maroon and gold', bg: '#fffaf5', c1: '#7a1f3d', c2: '#d9a441', c3: '#f5e6d8' },
                    { name: 'Green', bg: '#ffffff', c1: '#065f46', c2: '#34d399', c3: '#a7f3d0' },
                    { name: 'Blue sky', bg: '#ffffff', c1: '#1e3a8a', c2: '#38bdf8', c3: '#e0f2fe' },
                    { name: 'Teal', bg: '#ffffff', c1: '#0f2747', c2: '#2fb6c9', c3: '#e6f6f8' },
                    { name: 'School', bg: '#fffbea', c1: '#2563eb', c2: '#f59e0b', c3: '#fde68a' },
                    { name: 'Orange', bg: '#f8fafc', c1: '#334155', c2: '#f97316', c3: '#fed7aa' },
                    { name: 'Purple', bg: '#ffffff', c1: '#4c1d95', c2: '#a78bfa', c3: '#ede9fe' },
                    { name: 'Pink', bg: '#fff7fb', c1: '#9d174d', c2: '#f472b6', c3: '#fce7f3' },
                    { name: 'Black and gold', bg: '#111827', c1: '#d4af37', c2: '#f5e7b2', c3: '#1f2937' },
                ],

                init() {
                    this.lastSnap = this.savedSnap = this.snap();
                    this.$watch('page', () => { this.changed(); });
                    this.$watch('w', () => this.$nextTick(() => this.fit()));
                    this.$watch('h', () => this.$nextTick(() => this.fit()));
                    this.$watch('showSample', () => this.refit());
                    new ResizeObserver(() => this.fit()).observe(this.$refs.stage);
                    window.addEventListener('resize', () => this.fit());
                    this.fit();
                    this.refit();
                    if (document.fonts && document.fonts.ready) document.fonts.ready.then(() => this.refit());
                },

                // ---------------------------------------------------------- the page and its size on screen
                get sel() { return this.page.elements.find((e) => e.id === this.selId) || null; },
                /** The page as big as the stage allows, at every size: the stage is the builder's share of the window
                 *  (beside the panel on a computer, over it on a phone or tablet), so the builder never makes the window
                 *  scroll. 2 px spare, so a page that just fits never brings in a scroll bar. */
                fit() {
                    const stage = this.$refs.stage;
                    if (!stage) return;
                    const cs = getComputedStyle(stage);
                    const room = Math.max(120, stage.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight) - 2);
                    const tall = Math.max(80, stage.clientHeight - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom) - 2);
                    this.boxWidth = Math.round(Math.min(room, tall * this.w / this.h) * this.zoom);
                },
                zoomBy(d) { this.zoom = Math.min(3, Math.max(0.4, Math.round((this.zoom + d) * 100) / 100)); this.fit(); },
                refit() {
                    cancelAnimationFrame(this._fit);
                    this._fit = requestAnimationFrame(() => { if (this.$refs.sheet) window.certFit(this.$refs.sheet); });
                },
                paperLabel() {
                    const p = this.cfg.papers.find((x) => x.key === this.paper);
                    const size = this.fmt(this.w) + ' × ' + this.fmt(this.h) + ' mm';
                    return this.paper === 'custom' ? 'Custom · ' + size : (p ? p.label.split(' (')[0] : '') + ' · ' + (this.orientation === 'portrait' ? 'standing up' : 'lying down') + ' · ' + size;
                },
                fmt(v) { return String(Math.round(v * 10) / 10); },
                inUnit(mm) { return this.unit === 'in' ? Math.round(mm / 25.4 * 100) / 100 : Math.round(mm * 10) / 10; },

                // ---------------------------------------------------------- drawing (the same as Certificates::sheet())
                r3(v) { return Math.round(v * 1000) / 1000; },
                mm(v) { return 'calc(var(--u)*' + this.r3(v) + ')'; },
                pt(v) { return this.mm(v * 0.3528); },
                esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c])); },
                fill(tx) { return this.showSample ? String(tx || '').replace(/\{([a-z_]+)\}/g, (m, k) => (k in this.cfg.sample ? this.cfg.sample[k] : m)) : String(tx || ''); },
                lines(tx) { return this.esc(this.fill(tx)).replace(/\n/g, '<br>'); },
                url(path) { return path ? (this.urls[path] || this.cfg.assetUrl + '?p=' + encodeURIComponent(path)) : null; },
                font(key) { return (this.fonts[key] || this.fonts.jakarta).css; },
                kind(el) { return { logo: 'image' }[el.t] || el.t; },
                pageStyle() {
                    const p = this.page;
                    let s = '--w:' + this.w + ';--h:' + this.h + ';--bg:' + p.bg + ';--c1:' + p.c1 + ';--c2:' + p.c2 + ';--c3:' + p.c3
                        + ';width:calc(var(--u)*' + this.w + ');height:calc(var(--u)*' + this.h + ');background-color:' + p.bg + ';font-family:' + this.font(p.font);
                    const bg = this.url(p.bgImage);
                    if (bg) {
                        const dim = Number(p.bgDim) || 0;
                        s += ';background-image:' + (dim > 0 ? 'linear-gradient(rgba(255,255,255,' + dim + '),rgba(255,255,255,' + dim + ')),' : '') + "url('" + bg.replace(/'/g, '%27') + "');background-size:cover;background-position:center";
                    }
                    return s;
                },
                thumbStyle() {
                    const p = this.page;
                    return '--w:' + this.w + ';--h:' + this.h + ';--bg:' + p.bg + ';--c1:' + p.c1 + ';--c2:' + p.c2 + ';--c3:' + p.c3 + ';width:calc(var(--u)*' + this.w + ');height:calc(var(--u)*' + this.h + ');background-color:' + p.bg;
                },
                frameHtml(key) { return (this.frames[key] || this.frames.none).html; },
                boxStyle(el) {
                    return 'left:' + this.r3(el.x * 100) + '%;top:' + this.r3(el.y * 100) + '%;width:' + this.r3(el.w * 100) + '%;height:' + this.r3(el.h * 100) + '%'
                        + (el.rot ? ';transform:rotate(' + el.rot + 'deg)' : '');
                },
                marginStyle() { const m = 5; return 'left:' + (m / this.w * 100) + '%;right:' + (m / this.w * 100) + '%;top:' + (m / this.h * 100) + '%;bottom:' + (m / this.h * 100) + '%'; },
                elStyle(el) {
                    const box = this.boxStyle(el);
                    const align = { l: 'left', c: 'center', r: 'right' };
                    const items = { l: 'flex-start', c: 'center', r: 'flex-end' };
                    switch (el.t) {
                        case 'text':
                            return box + ';font-family:' + this.font(el.font) + ';font-size:' + this.pt(el.size) + ';color:' + el.color + ';font-weight:' + el.weight
                                + (el.italic ? ';font-style:italic' : '') + ';text-align:' + align[el.align] + ';align-items:' + items[el.align]
                                + (el.upper ? ';text-transform:uppercase' : '') + ';letter-spacing:' + el.ls + 'em;line-height:' + el.lh;
                        case 'image':
                        case 'logo':
                            return box + ';opacity:' + el.op;
                        case 'signature':
                            return box + ';color:' + el.color + ';font-family:' + this.font(el.font) + ';font-size:' + this.pt(el.size);
                        case 'shape':
                            return box + ';background:' + (el.fill === 'none' ? 'transparent' : el.fill) + ';opacity:' + el.op
                                + (el.stroke !== 'none' && el.sw > 0 ? ';border:' + this.mm(el.sw) + ' solid ' + el.stroke : '')
                                + ';border-radius:' + (el.shape === 'circle' ? '50%' : (el.shape === 'pill' ? '9999px' : this.mm(el.rad)));
                        default:
                            return box;
                    }
                },
                elHtml(el) {
                    switch (el.t) {
                        case 'text':
                            return '<div class="cert-tx">' + this.lines(el.tx) + '</div>';
                        case 'image': {
                            const src = this.url(el.src);
                            return src ? '<img src="' + this.esc(src) + '" alt="" style="width:100%;height:100%;object-fit:' + el.fit + ';border-radius:' + this.mm(el.rad) + '">' : '<span class="cert-ph">Picture</span>';
                        }
                        case 'logo':
                            return this.cfg.logoUrl ? '<img src="' + this.esc(this.cfg.logoUrl) + '" alt="" style="width:100%;height:100%;object-fit:contain">' : '<span class="cert-ph">Your logo</span>';
                        case 'signature': {
                            const src = this.url(el.src);
                            return '<div class="cert-sig-pic">' + (src ? '<img src="' + this.esc(src) + '" alt="">' : '') + '</div>'
                                + '<div class="cert-sig-line" style="border-top:' + this.mm(0.35) + ' solid ' + el.line + '"></div>'
                                + '<div class="cert-sig-name">' + this.esc(this.fill(el.name)) + '</div>'
                                + '<div class="cert-sig-role">' + this.esc(this.fill(el.role)) + '</div>';
                        }
                        case 'seal': {
                            const seal = this.seals[el.style] || this.seals.rosette;
                            const [cx, cy, r] = seal.text;
                            const bw = el.w * this.w;
                            const bh = el.h * this.h;
                            const side = Math.min(bw, bh);
                            const where = 'left:' + this.mm((bw - side) / 2 + side * (cx - r) / 100) + ';top:' + this.mm((bh - side) / 2 + side * (cy - r) / 100)
                                + ';width:' + this.mm(side * 2 * r / 100) + ';height:' + this.mm(side * 2 * r / 100);
                            return seal.html + '<div class="cert-seal-tx" style="' + where + ';color:' + el.color + ';font-family:' + this.font(el.font) + ';font-size:' + this.pt(el.size) + '">' + this.lines(el.tx) + '</div>';
                        }
                        case 'line':
                            return '<div style="position:absolute;left:0;right:0;top:50%;border-top:' + this.mm(el.sw) + ' ' + el.style + ' ' + el.color + ';transform:translateY(-50%)"></div>';
                        default:
                            return '';
                    }
                },
                typeLabel(el) { return { text: 'Text', image: 'Picture', logo: 'Logo', signature: 'Signature', seal: 'Seal', shape: 'Shape', line: 'Line' }[el.t] || el.t; },
                layerLabel(el) {
                    if (el.t === 'text') return el.tx.replace(/\s+/g, ' ').slice(0, 40) || '(empty)';
                    if (el.t === 'signature') return el.name || el.role || '';
                    if (el.t === 'seal') return (this.seals[el.style] || {}).label || '';
                    if (el.t === 'shape') return { rect: 'Box', circle: 'Circle', pill: 'Pill' }[el.shape] || '';
                    return '';
                },

                // ---------------------------------------------------------- changes, undo, saving
                snap() { return JSON.stringify({ page: this.page, w: this.w, h: this.h, paper: this.paper, orientation: this.orientation }); },
                isDirty() { return this.snap() !== this.savedSnap || this.name !== this.savedName; },
                changed() {
                    this.refit();
                    clearTimeout(this._commit);
                    this._commit = setTimeout(() => this.commit(), 350);
                },
                commit() {
                    clearTimeout(this._commit);
                    const s = this.snap();
                    if (s === this.lastSnap) return;
                    this.history.push(this.lastSnap);
                    if (this.history.length > 80) this.history.shift();
                    this.future = [];
                    this.lastSnap = s;
                },
                restore(s) {
                    const d = JSON.parse(s);
                    this.lastSnap = s;
                    this.page = d.page;
                    this.w = d.w;
                    this.h = d.h;
                    this.paper = d.paper;
                    this.orientation = d.orientation;
                    if (!this.sel) { this.selId = null; if (this.tab === 'sel') this.tab = 'add'; }
                    this.refit();
                },
                undo() {
                    this.commit();
                    if (!this.history.length) return;
                    this.future.push(this.lastSnap);
                    this.restore(this.history.pop());
                },
                redo() {
                    if (!this.future.length) return;
                    this.history.push(this.lastSnap);
                    this.restore(this.future.pop());
                },
                async save() {
                    if (this.saving) return false;
                    this.commit();
                    this.saving = true;
                    try {
                        const data = await Meetly.api('PUT', this.cfg.routes.save, { name: this.name, paper: this.paper, orientation: this.orientation, w: this.w, h: this.h, page: this.page });
                        const keep = this.selId;
                        this.page = data.page;
                        this.w = Number(data.w);
                        this.h = Number(data.h);
                        this.selId = this.page.elements.some((e) => e.id === keep) ? keep : null;
                        this.lastSnap = this.savedSnap = this.snap();
                        this.savedName = this.name;
                        Meetly.toast(data.message || 'Saved.');
                        return true;
                    } catch (e) {
                        Meetly.toast(e.message, 'error');
                        return false;
                    } finally {
                        this.saving = false;
                    }
                },
                async preview() {
                    const win = window.open('about:blank', '_blank');
                    const ok = !this.isDirty() || await this.save();
                    if (!win) { if (ok) window.location.href = this.cfg.routes.preview; return; }
                    if (ok) win.location.href = this.cfg.routes.preview; else win.close();
                },
                leaving(e) { if (this.isDirty()) { e.preventDefault(); e.returnValue = ''; } },

                // ---------------------------------------------------------- picking, adding, removing
                select(el) {
                    this.selId = el ? el.id : null;
                    if (el) this.tab = 'sel';
                    else if (this.tab === 'sel') this.tab = 'add';
                },
                newId() { return 'e' + Date.now().toString(36).slice(-5) + Math.random().toString(36).slice(2, 6); },
                scale() { return Math.min(this.w, this.h) / 210; },
                add(type, more = {}) {
                    if (this.page.elements.length >= this.cfg.maxElements) { Meetly.toast('A design can have up to ' + this.cfg.maxElements + ' things on it.', 'error'); return null; }
                    const k = this.scale();
                    const p = this.page;
                    const base = { id: this.newId(), t: type, x: 0.3, y: 0.42, w: 0.4, h: 0.1, rot: 0, lock: false };
                    const byType = {
                        text: { tx: 'Your words here', font: p.font, size: Math.round(14 * k * 2) / 2, color: p.c1 === '#ffffff' ? '#111827' : p.c1, weight: 400, italic: false, align: 'c', upper: false, ls: 0, lh: 1.25, h: 0.07 },
                        image: { src: null, fit: 'contain', rad: 0, op: 1, x: 0.4, y: 0.35, w: 0.2, h: 0.2 },
                        logo: { op: 1, x: 0.42, y: 0.08, w: 0.16, h: 0.09 },
                        signature: { src: null, name: '{host}', role: 'Host', font: p.font, color: '#111827', line: p.c1, size: Math.round(11 * k * 2) / 2, x: 0.38, y: 0.7, w: 0.24, h: 0.15 },
                        seal: { style: 'rosette', tx: '', color: '#ffffff', size: Math.round(8 * k * 2) / 2, font: 'cinzel', x: 0.44, y: 0.62, w: 0.12, h: 0.12 * this.w / this.h },
                        shape: { shape: 'rect', fill: p.c3, stroke: 'none', sw: 0, rad: 0, op: 1, x: 0.35, y: 0.4, w: 0.3, h: 0.2 },
                        line: { color: p.c2, sw: 0.5, style: 'solid', x: 0.3, y: 0.55, w: 0.4, h: 0.012 },
                    }[type];
                    const el = Object.assign(base, byType, more);
                    if (more.size) el.size = Math.round(more.size * k * 2) / 2;
                    p.elements.push(el);
                    this.select(el);
                    this.commit();
                    return el;
                },
                duplicate() {
                    const el = this.sel;
                    if (!el || this.page.elements.length >= this.cfg.maxElements) return;
                    const copy = JSON.parse(JSON.stringify(el));
                    copy.id = this.newId();
                    copy.x = Math.min(0.95, el.x + 0.02);
                    copy.y = Math.min(0.95, el.y + 0.02);
                    copy.lock = false;
                    this.page.elements.splice(this.page.elements.indexOf(el) + 1, 0, copy);
                    this.select(copy);
                },
                remove() {
                    const el = this.sel;
                    if (!el) return;
                    this.page.elements.splice(this.page.elements.indexOf(el), 1);
                    this.select(null);
                },
                toggleLock() { if (this.sel) this.sel.lock = !this.sel.lock; },
                order(step) {
                    const list = this.page.elements;
                    const i = list.indexOf(this.sel);
                    const j = i + step;
                    if (i < 0 || j < 0 || j >= list.length) return;
                    [list[i], list[j]] = [list[j], list[i]];
                },
                center(axis) {
                    const el = this.sel;
                    if (!el) return;
                    if (axis === 'x') el.x = Math.round((0.5 - el.w / 2) * 10000) / 10000;
                    else el.y = Math.round((0.5 - el.h / 2) * 10000) / 10000;
                },
                setSeal(style) {
                    const el = this.sel;
                    if (!el) return;
                    el.style = style;
                    if (style === 'stamp' && el.color === '#ffffff') el.color = this.page.c1;
                },
                editText(el) {
                    if (el.t !== 'text') return;
                    this.select(el);
                    this.$nextTick(() => { const ta = this.$refs.tx; if (ta) { ta.focus(); ta.select(); } });
                },
                insertField(k) {
                    const el = this.sel;
                    const ta = this.$refs.tx;
                    const token = '{' + k + '}';
                    if (!el) return;
                    const at = ta ? ta.selectionStart : el.tx.length;
                    const end = ta ? ta.selectionEnd : el.tx.length;
                    el.tx = el.tx.slice(0, at) + token + el.tx.slice(end);
                    this.$nextTick(() => { if (ta) { ta.focus(); ta.setSelectionRange(at + token.length, at + token.length); } });
                },
                mmOf(k) { const el = this.sel; return el ? Math.round(el[k] * (k === 'x' || k === 'w' ? this.w : this.h) * 10) / 10 : ''; },
                setMm(k, value) {
                    const el = this.sel;
                    const v = parseFloat(value);
                    if (!el || Number.isNaN(v)) return;
                    let f = v / (k === 'x' || k === 'w' ? this.w : this.h);
                    if (k === 'w' || k === 'h') f = Math.max(k === 'w' ? 0.01 : 0.005, f);
                    el[k] = Math.round(f * 10000) / 10000;
                },

                // ---------------------------------------------------------- paper
                setPaper(key) {
                    const p = this.cfg.papers.find((x) => x.key === key);
                    if (!p) return;
                    const before = Math.min(this.w, this.h);
                    this.paper = key;
                    if (key !== 'custom') {
                        const [w, h] = this.orientation === 'portrait' ? [p.w, p.h] : [p.h, p.w];
                        this.resize(w, h, before);
                    }
                    this.commit();
                },
                setOrientation(o) {
                    if (o === this.orientation) return;
                    this.orientation = o;
                    this.resize(this.h, this.w, Math.min(this.w, this.h));
                    this.commit();
                },
                setCustom(side, value) {
                    let v = parseFloat(value);
                    if (Number.isNaN(v)) return;
                    if (this.unit === 'in') v *= 25.4;
                    v = Math.round(Math.min(600, Math.max(50, v)) * 10) / 10;
                    const before = Math.min(this.w, this.h);
                    const w = side === 'w' ? v : this.w;
                    const h = side === 'h' ? v : this.h;
                    this.orientation = w >= h ? 'landscape' : 'portrait';
                    this.resize(w, h, before);
                    this.commit();
                },
                resize(w, h, before) {
                    const k = Math.min(w, h) / before;
                    this.w = Number(w);
                    this.h = Number(h);
                    if (Math.abs(k - 1) < 0.001) return;
                    const limits = { text: [4, 160], signature: [5, 40], seal: [4, 40] };
                    this.page.elements.forEach((el) => {
                        const lim = limits[el.t];
                        if (lim) el.size = Math.min(lim[1], Math.max(lim[0], Math.round(el.size * k * 10) / 10));
                    });
                },
                usePalette(pal) { Object.assign(this.page, { bg: pal.bg, c1: pal.c1, c2: pal.c2, c3: pal.c3 }); },

                // ---------------------------------------------------------- pictures
                async upload(file) {
                    if (!file) return null;
                    if (!/^image\/(png|jpe?g|webp)$/.test(file.type)) { Meetly.toast('Pick a picture: JPG, PNG or WebP.', 'error'); return null; }
                    let blob = file;
                    try {
                        const bmp = await createImageBitmap(file);
                        const big = Math.max(bmp.width, bmp.height);
                        if (file.size > 3500000 || big > 3000) {
                            const k = Math.min(1, 2400 / big);
                            const cv = document.createElement('canvas');
                            cv.width = Math.max(1, Math.round(bmp.width * k));
                            cv.height = Math.max(1, Math.round(bmp.height * k));
                            cv.getContext('2d').drawImage(bmp, 0, 0, cv.width, cv.height);
                            const png = file.type !== 'image/jpeg';
                            blob = await new Promise((r) => cv.toBlob(r, png ? 'image/png' : 'image/jpeg', 0.88));
                            if (blob && blob.size > 3900000) blob = await new Promise((r) => cv.toBlob(r, 'image/jpeg', 0.85));
                        }
                        bmp.close();
                    } catch (e) {
                        Meetly.toast('That picture could not be opened. Try a JPG or PNG.', 'error');
                        return null;
                    }
                    const body = new FormData();
                    body.append('picture', blob, blob.type === 'image/jpeg' ? 'picture.jpg' : (blob.type === 'image/webp' ? 'picture.webp' : 'picture.png'));
                    try {
                        Meetly.toast('Adding the picture…', 'info');
                        const data = await Meetly.api('POST', this.cfg.routes.picture, body);
                        this.urls[data.path] = data.url;
                        return data;
                    } catch (e) {
                        Meetly.toast(e.message, 'error');
                        return null;
                    }
                },
                async addPicture(e) {
                    const file = e.target.files && e.target.files[0];
                    e.target.value = '';
                    const dims = file ? await createImageBitmap(file).then((b) => { const d = [b.width, b.height]; b.close(); return d; }).catch(() => null) : null;
                    const data = await this.upload(file);
                    if (!data) return;
                    const el = this.add('image', { src: data.path });
                    if (el && dims) {
                        el.w = 0.25;
                        el.h = Math.min(0.6, Math.round(el.w * this.w * dims[1] / dims[0] / this.h * 10000) / 10000);
                        el.x = 0.375;
                        el.y = Math.round((0.5 - el.h / 2) * 10000) / 10000;
                    }
                },
                async pickInto(e, key) {
                    const file = e.target.files && e.target.files[0];
                    e.target.value = '';
                    const el = this.sel;
                    const data = await this.upload(file);
                    if (data && el) el[key] = data.path;
                },
                async pickBackground(e) {
                    const file = e.target.files && e.target.files[0];
                    e.target.value = '';
                    const data = await this.upload(file);
                    if (data) this.page.bgImage = data.path;
                },

                // ---------------------------------------------------------- dragging and resizing
                startMove(e, el) {
                    if (e.button !== undefined && e.button !== 0) return;
                    e.preventDefault();
                    if (document.activeElement && document.activeElement !== document.body) document.activeElement.blur();
                    this.select(el);
                    if (el.lock) return;
                    this.begin(e, el, 'move');
                },
                startResize(e, dir) {
                    const el = this.sel;
                    if (!el || el.lock) return;
                    this.begin(e, el, dir);
                },
                begin(e, el, mode) {
                    const rect = this.$refs.sheet.getBoundingClientRect();
                    this.drag = { el, mode, sx: e.clientX, sy: e.clientY, rect, o: { x: el.x, y: el.y, w: el.w, h: el.h }, moved: false };
                    const move = (ev) => this.dragTo(ev);
                    const up = () => {
                        window.removeEventListener('pointermove', move);
                        window.removeEventListener('pointerup', up);
                        window.removeEventListener('pointercancel', up);
                        this.guideV = this.guideH = false;
                        if (this.drag && this.drag.moved) this.commit();
                        this.drag = null;
                    };
                    window.addEventListener('pointermove', move);
                    window.addEventListener('pointerup', up);
                    window.addEventListener('pointercancel', up);
                },
                dragTo(ev) {
                    const d = this.drag;
                    if (!d) return;
                    const dx = (ev.clientX - d.sx) / d.rect.width;
                    const dy = (ev.clientY - d.sy) / d.rect.height;
                    if (!d.moved && Math.abs(ev.clientX - d.sx) + Math.abs(ev.clientY - d.sy) < 3) return;
                    d.moved = true;
                    const el = d.el;
                    const o = d.o;
                    const r4 = (v) => Math.round(v * 10000) / 10000;
                    if (d.mode === 'move') {
                        let x = o.x + dx;
                        let y = o.y + dy;
                        const snapX = 6 / d.rect.width;
                        const snapY = 6 / d.rect.height;
                        this.guideV = Math.abs(x + o.w / 2 - 0.5) < snapX;
                        this.guideH = Math.abs(y + o.h / 2 - 0.5) < snapY;
                        if (this.guideV) x = 0.5 - o.w / 2;
                        if (this.guideH) y = 0.5 - o.h / 2;
                        el.x = r4(Math.min(1.2, Math.max(-0.2, x)));
                        el.y = r4(Math.min(1.2, Math.max(-0.2, y)));
                        return;
                    }
                    let { x, y, w, h } = o;
                    if (d.mode.includes('e')) w = o.w + dx;
                    if (d.mode.includes('w')) { w = o.w - dx; x = o.x + dx; }
                    if (d.mode.includes('s')) h = o.h + dy;
                    if (d.mode.includes('n')) { h = o.h - dy; y = o.y + dy; }
                    if (ev.shiftKey && d.mode.length === 2) {
                        const ratio = (o.w * d.rect.width) / (o.h * d.rect.height);
                        const hFromW = (w * d.rect.width / ratio) / d.rect.height;
                        if (d.mode.includes('n')) y = o.y + o.h - hFromW;
                        h = hFromW;
                    }
                    const minW = 0.01;
                    const minH = 0.005;
                    if (w < minW) { if (d.mode.includes('w')) x -= minW - w; w = minW; }
                    if (h < minH) { if (d.mode.includes('n')) y -= minH - h; h = minH; }
                    Object.assign(el, { x: r4(x), y: r4(y), w: r4(w), h: r4(h) });
                },

                // ---------------------------------------------------------- keys
                key(e) {
                    const mod = e.ctrlKey || e.metaKey;
                    if (mod && e.key.toLowerCase() === 's') { e.preventDefault(); this.save(); return; }
                    const t = e.target;
                    if (t && (t.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName))) return;
                    if (mod && e.key.toLowerCase() === 'z') { e.preventDefault(); if (e.shiftKey) this.redo(); else this.undo(); return; }
                    if (mod && e.key.toLowerCase() === 'y') { e.preventDefault(); this.redo(); return; }
                    const el = this.sel;
                    if (!el) return;
                    if (mod && e.key.toLowerCase() === 'd') { e.preventDefault(); this.duplicate(); return; }
                    if (e.key === 'Delete' || e.key === 'Backspace') { e.preventDefault(); this.remove(); return; }
                    if (e.key === 'Escape') { this.select(null); return; }
                    const step = e.shiftKey ? 5 : 1;
                    const moves = { ArrowLeft: ['x', -step / this.w], ArrowRight: ['x', step / this.w], ArrowUp: ['y', -step / this.h], ArrowDown: ['y', step / this.h] };
                    if (moves[e.key] && !el.lock) {
                        e.preventDefault();
                        const [k, d] = moves[e.key];
                        el[k] = Math.round((el[k] + d) * 10000) / 10000;
                    }
                },
            });
        </script>
    </x-slot:scripts>
</x-layouts.app>
