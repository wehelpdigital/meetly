@props(['priority' => false])
{{-- The Live Studio: the stage (what everyone sees and what gets recorded) and the host's studio panel. --}}
<figure {{ $attributes->merge(['class' => 'relative']) }}>
    <figcaption class="sr-only">The LemonJuice Live Studio: two hosts side by side with lower thirds, a gold frame, falling stars from a Christmas occasion pack, a scrolling banner, and the studio panel with layouts, overlays, soundboard and music.</figcaption>
    <div aria-hidden="true" class="absolute -inset-6 -z-10 rounded-[3rem] bg-gradient-to-tr from-lemon-400/20 via-accent-300/20 to-amber-300/25 blur-2xl"></div>

    <div class="grid grid-cols-1 overflow-hidden rounded-[1.4rem] bg-ink-900 shadow-[0_30px_80px_-20px_rgb(28_29_22/0.45)] ring-1 ring-ink-900/10 lg:grid-cols-[minmax(0,1fr)_17rem]">
        {{-- Stage --}}
        <div class="relative bg-ink-950 p-2.5 sm:p-4">
            <div class="relative aspect-video overflow-hidden rounded-xl bg-gradient-to-br from-brand-900 via-ink-900 to-brand-950 p-[3px]">
                {{-- Gold frame --}}
                <div class="absolute inset-0 rounded-xl bg-gradient-to-br from-amber-200 via-amber-500 to-amber-200 opacity-90"></div>
                <div class="relative grid size-full grid-cols-2 gap-1.5 overflow-hidden rounded-[10px] bg-ink-950 p-1.5 sm:gap-2 sm:p-2">
                    @foreach ([
                        ['meet-podcaster-headphones', 'Aisha Bello', 'Host', 'object-[50%_30%]', 'A podcast host with headphones in the studio layout'],
                        ['meet-presenter', 'Marco Reyes', 'Guest · Teacher', 'object-[50%_25%]', 'A guest speaking in the side-by-side layout'],
                    ] as [$file, $name, $role, $pos, $alt])
                        <div class="relative overflow-hidden rounded-lg">
                            <x-marketing.photo :src="'images/marketing/' . $file . '.webp'" :alt="$alt" :priority="$priority && $loop->first" :eager="$priority"
                                sizes="(min-width: 1024px) 340px, 48vw" class="absolute inset-0 size-full object-cover {{ $pos }}" />
                            <div class="absolute bottom-1.5 left-1.5 flex overflow-hidden rounded-md shadow-lg sm:bottom-3 sm:left-3">
                                <span class="w-1 bg-amber-400"></span>
                                <div class="bg-ink-950/85 px-2 py-0.5 backdrop-blur sm:px-3 sm:py-1">
                                    <p class="text-[10px] leading-tight font-extrabold text-white sm:text-sm">{{ $name }}</p>
                                    <p class="text-[8px] leading-tight font-semibold text-amber-200 sm:text-[11px]">{{ $role }}</p>
                                </div>
                            </div>
                        </div>
                    @endforeach

                    {{-- Falling stars (occasion pack) --}}
                    <div aria-hidden="true" class="pointer-events-none absolute inset-0">
                        @foreach ([[8, 10, 4, 0], [22, 30, 3, -1], [41, 6, 5, -3], [57, 22, 3, -2], [71, 12, 4, -4], [88, 34, 3, -1.5], [15, 52, 3, -2.5], [64, 48, 4, -0.5], [93, 8, 3, -3.5], [33, 40, 3, -4.5]] as [$x, $y, $s, $d])
                            <x-lucide-star class="absolute animate-float fill-amber-300 text-amber-200 drop-shadow-[0_0_6px_rgb(252_211_77/0.8)]" style="left: {{ $x }}%; top: {{ $y }}%; width: {{ $s * 0.25 }}rem; height: {{ $s * 0.25 }}rem; animation-delay: {{ $d }}s;" />
                        @endforeach
                    </div>

                    {{-- Occasion badge --}}
                    <span class="absolute top-2.5 left-1/2 -translate-x-1/2 rounded-full bg-accent-500 px-2.5 py-0.5 text-[9px] font-extrabold tracking-wider text-white uppercase shadow-lg sm:top-4 sm:px-3.5 sm:py-1 sm:text-xs">Maligayang Pasko!</span>
                </div>
            </div>
            {{-- Banner / ticker --}}
            <div class="mt-2 flex items-center overflow-hidden rounded-lg bg-white text-[10px] font-bold text-ink-900 sm:mt-3 sm:text-sm">
                <span class="flex items-center gap-1.5 bg-accent-500 px-2.5 py-1.5 text-white sm:px-3 sm:py-2"><span class="size-1.5 animate-pulse-dot rounded-full bg-white"></span> LIVE</span>
                <span class="truncate px-3">Episode 12 · Teaching in 2027: what changes in the classroom · Send questions in the chat</span>
            </div>
        </div>

        {{-- Studio panel --}}
        <div class="border-t border-white/5 bg-ink-900 p-4 text-white lg:border-t-0 lg:border-l">
            <div class="flex items-center justify-between">
                <p class="flex items-center gap-2 text-sm font-extrabold"><x-lucide-wand-sparkles class="size-4 text-lemon-300" /> Studio</p>
                <span class="rounded-full bg-accent-500/15 px-2 py-0.5 text-[10px] font-bold text-accent-300 ring-1 ring-accent-500/30">REC 08:21</span>
            </div>

            <p class="mt-4 text-[11px] font-bold tracking-wide text-ink-400 uppercase">Layout</p>
            <div class="mt-2 grid grid-cols-6 gap-1.5 lg:grid-cols-3" aria-hidden="true">
                @foreach (['layout-grid' => false, 'square-split-horizontal' => true, 'presentation' => false, 'picture-in-picture-2' => false, 'user-round' => false, 'monitor-up' => false] as $icon => $on)
                    <span class="grid h-9 place-items-center rounded-lg {{ $on ? 'bg-brand-600 text-white ring-2 ring-brand-300' : 'bg-white/5 text-ink-300 ring-1 ring-white/10' }}">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-4" />
                    </span>
                @endforeach
            </div>

            <p class="mt-4 text-[11px] font-bold tracking-wide text-ink-400 uppercase">On the stage</p>
            <ul class="mt-2 grid grid-cols-2 gap-1.5 text-xs font-semibold sm:grid-cols-3 lg:grid-cols-1">
                @foreach ([['Lower thirds', true], ['Banner', true], ['Frame · Gold', true], ['Pasko pack', true], ['Hot-seat timer', false]] as [$label, $on])
                    <li class="flex items-center justify-between rounded-lg bg-white/5 px-2.5 py-2 ring-1 ring-white/10">
                        {{ $label }}
                        <span class="relative h-4 w-7 rounded-full {{ $on ? 'bg-emerald-500' : 'bg-ink-600' }}"><span class="absolute top-0.5 size-3 rounded-full bg-white {{ $on ? 'right-0.5' : 'left-0.5' }}"></span></span>
                    </li>
                @endforeach
            </ul>

            <p class="mt-4 text-[11px] font-bold tracking-wide text-ink-400 uppercase">Soundboard</p>
            <div class="mt-2 grid grid-cols-4 gap-1.5 text-[11px] font-bold lg:grid-cols-2">
                <span class="rounded-lg bg-lemon-400/15 px-2 py-1.5 text-center text-lemon-200 ring-1 ring-brand-400/30">Applause</span>
                <span class="rounded-lg bg-accent-500/20 px-2 py-1.5 text-center text-accent-200 ring-1 ring-accent-400/30">Drumroll</span>
                <span class="rounded-lg bg-amber-500/20 px-2 py-1.5 text-center text-amber-200 ring-1 ring-amber-400/30">Ta-da!</span>
                <span class="rounded-lg bg-emerald-500/20 px-2 py-1.5 text-center text-emerald-200 ring-1 ring-emerald-400/30">Cheer</span>
            </div>

            <div class="mt-4 flex items-center gap-3 rounded-xl bg-white/5 p-2.5 ring-1 ring-white/10">
                <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-brand-600"><x-lucide-music class="size-4" /></span>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-xs font-bold">Background music · Lo-fi</p>
                    <div class="mt-1.5 h-1 rounded-full bg-white/10"><div class="h-1 w-2/5 rounded-full bg-brand-400"></div></div>
                </div>
            </div>
        </div>
    </div>
</figure>
