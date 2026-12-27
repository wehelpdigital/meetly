@props(['priority' => false])
{{--
    The hero product shot, built in HTML/CSS: a browser window with a LemonJuice
    meeting (real photos), the Live Studio on top (lower third, hot-seat
    timer, a pinned chat message, reactions), the control bar and a REC badge.
--}}
<figure {{ $attributes->merge(['class' => 'relative']) }}>
    <figcaption class="sr-only">A LemonJuice meeting in the browser: six people on video, a lower third naming the host, a hot-seat timer, a pinned chat message and the recording badge.</figcaption>

    {{-- Glow behind the window --}}
    <div aria-hidden="true" class="absolute -inset-6 -z-10 rounded-[3rem] bg-gradient-to-tr from-lemon-400/25 via-lemon-300/15 to-accent-400/25 blur-2xl"></div>

    <div class="overflow-hidden rounded-2xl bg-ink-900 shadow-[0_30px_80px_-20px_rgb(28_29_22/0.45)] ring-1 ring-ink-900/10 sm:rounded-[1.4rem]">
        {{-- Browser chrome --}}
        <div class="flex items-center gap-3 border-b border-white/5 bg-ink-800 px-3 py-2.5 sm:px-4">
            <div class="flex gap-1.5" aria-hidden="true">
                <span class="size-2.5 rounded-full bg-[#ff5f57]"></span>
                <span class="size-2.5 rounded-full bg-[#febc2e]"></span>
                <span class="size-2.5 rounded-full bg-[#28c840]"></span>
            </div>
            <div class="mx-auto flex min-w-0 items-center gap-2 rounded-lg bg-ink-950/70 px-3 py-1 text-[11px] font-medium text-ink-300 sm:text-xs">
                <x-lucide-lock class="size-3 shrink-0 text-emerald-400" />
                <span class="truncate">lemonjuice.io/m/team-sync</span>
            </div>
            <span class="flex items-center gap-1.5 rounded-full bg-accent-500 px-2 py-0.5 text-[10px] font-extrabold tracking-wider text-white sm:text-[11px]">
                <span class="size-1.5 animate-pulse-dot rounded-full bg-white"></span> REC 12:48
            </span>
        </div>

        {{-- Stage --}}
        <div class="relative bg-ink-950 p-2 sm:p-3">
            <div class="grid grid-cols-2 gap-2 sm:aspect-[16/9.4] sm:grid-cols-3 sm:grid-rows-3 sm:gap-2.5">
                {{-- Speaker --}}
                <div class="relative col-span-2 aspect-video overflow-hidden rounded-xl bg-ink-800 ring-2 ring-brand-400 sm:row-span-2 sm:aspect-auto">
                    <x-marketing.photo src="images/marketing/meet-presenter.webp" alt="A host presenting to his team in a LemonJuice meeting" :priority="$priority" :eager="! $priority"
                        sizes="(min-width: 1280px) 520px, (min-width: 640px) 60vw, 95vw" class="absolute inset-0 size-full object-cover object-[50%_30%]" />
                    {{-- Hot-seat timer --}}
                    <div class="absolute top-2 right-2 flex items-center gap-1.5 rounded-lg bg-ink-950/75 px-2 py-1 text-[10px] font-bold text-white ring-1 ring-white/15 backdrop-blur sm:top-3 sm:right-3 sm:text-xs">
                        <x-lucide-timer class="size-3.5 text-amber-300" /> Hot seat <span class="font-mono tabular-nums text-amber-300">01:30</span>
                    </div>
                    {{-- Lower third --}}
                    <div class="absolute bottom-2 left-2 flex overflow-hidden rounded-lg shadow-lg sm:bottom-4 sm:left-4">
                        <span class="w-1 bg-accent-500 sm:w-1.5"></span>
                        <div class="bg-gradient-to-r from-brand-700 to-brand-500 px-2.5 py-1 sm:px-3.5 sm:py-1.5">
                            <p class="text-[11px] leading-tight font-extrabold text-white sm:text-sm">Marco Reyes</p>
                            <p class="text-[9px] leading-tight font-semibold text-lemon-100 sm:text-[11px]">Host · Q4 kick-off</p>
                        </div>
                    </div>
                    {{-- A chat message pinned on the stage --}}
                    <p class="absolute right-3 bottom-4 hidden max-w-[55%] rounded-lg bg-ink-950/80 px-3 py-1.5 text-xs font-medium text-white ring-1 ring-white/10 backdrop-blur md:block">
                        <span class="font-bold text-lemon-300">Ana in chat:</span> Salamat, Marco! Can we see this quarter's numbers? 📊
                    </p>
                    {{-- Floating reactions --}}
                    <div aria-hidden="true" class="absolute top-1/2 right-3 hidden -translate-y-1/2 flex-col items-center gap-1.5 sm:flex">
                        <span class="grid size-7 animate-float place-items-center rounded-full bg-accent-500 text-white shadow-lg"><x-lucide-heart class="size-3.5 fill-current" /></span>
                        <span class="grid size-7 animate-float place-items-center rounded-full bg-amber-400 text-ink-900 shadow-lg [animation-delay:-2s]"><x-lucide-party-popper class="size-3.5" /></span>
                    </div>
                </div>

                @foreach ([
                    ['meet-filipina-smiling', 'Joy', 'A participant smiling on camera', 'object-[50%_35%]', false],
                    ['meet-woman-laptop', 'Mika', 'A participant joining from her laptop', 'object-[50%_30%]', true],
                    ['meet-teacher-smiling', 'Grace', 'A teacher smiling during the call', 'object-[50%_30%]', false],
                    ['meet-podcaster-headphones', 'Aisha', 'A participant wearing headphones', 'object-[50%_30%]', false],
                    ['meet-woman-glasses', 'Lea', 'A participant in glasses smiling at the camera', 'object-[35%_25%]', false],
                ] as $i => [$file, $name, $alt, $pos, $muted])
                    <div class="relative aspect-video overflow-hidden rounded-xl bg-ink-800 {{ $i >= 2 ? 'hidden sm:block' : '' }} sm:aspect-auto">
                        <x-marketing.photo src="images/marketing/{{ $file }}.webp" :alt="$alt" :eager="true"
                            sizes="(min-width: 640px) 220px, 45vw" class="absolute inset-0 size-full object-cover {{ $pos }}" />
                        <span class="absolute bottom-1.5 left-1.5 flex items-center gap-1 rounded-md bg-ink-950/65 px-1.5 py-0.5 text-[10px] font-semibold text-white backdrop-blur sm:text-[11px]">
                            @if ($muted)<x-lucide-mic-off class="size-3 text-accent-300" />@endif {{ $name }}
                        </span>
                    </div>
                @endforeach
            </div>


        </div>

        {{-- Control bar --}}
        <div class="flex items-center justify-between gap-2 border-t border-white/5 bg-ink-900 px-3 py-2.5 sm:px-4">
            <span class="hidden text-xs font-semibold text-ink-300 md:block">Q4 kick-off · 6 people</span>
            <div class="mx-auto flex items-center gap-1.5 sm:gap-2 md:mx-0" aria-hidden="true">
                @foreach (['mic', 'video', 'monitor-up', 'smile', 'message-square'] as $k => $icon)
                    <span class="grid size-8 place-items-center rounded-xl bg-white/8 text-ink-200 ring-1 ring-white/10 sm:size-9 {{ $k >= 3 ? 'hidden sm:grid' : '' }}">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-4" />
                    </span>
                @endforeach
                <span class="flex h-8 items-center gap-1.5 rounded-xl bg-brand-600 px-3 text-xs font-bold text-white shadow-glow sm:h-9">
                    <x-lucide-wand-sparkles class="size-4" /> Studio
                </span>
                <span class="flex h-8 items-center rounded-xl bg-accent-500 px-3 text-xs font-bold text-white sm:h-9">Leave</span>
            </div>
            <span class="hidden items-center gap-1 text-xs font-semibold text-ink-300 md:flex"><x-lucide-users class="size-4" /> 6</span>
        </div>
    </div>

    {{-- Floating cards (desktop) --}}
    <div aria-hidden="true" class="absolute top-16 -left-10 hidden w-52 rounded-2xl bg-white p-3.5 shadow-lift ring-1 ring-ink-100 xl:block">
        <p class="flex items-center gap-1.5 text-[11px] font-bold tracking-wide text-ink-500 uppercase"><x-lucide-volume-2 class="size-3.5 text-brand-600" /> Soundboard</p>
        <div class="mt-2.5 grid grid-cols-2 gap-1.5 text-[11px] font-semibold">
            <span class="rounded-lg bg-lemon-100 px-2 py-1.5 text-ink-900 ring-1 ring-lemon-200">Applause</span>
            <span class="rounded-lg bg-accent-50 px-2 py-1.5 text-accent-700 ring-1 ring-accent-100">Drumroll</span>
            <span class="rounded-lg bg-amber-50 px-2 py-1.5 text-amber-800 ring-1 ring-amber-100">Ta-da!</span>
            <span class="rounded-lg bg-emerald-50 px-2 py-1.5 text-emerald-700 ring-1 ring-emerald-100">Cheer</span>
        </div>
    </div>
    <div aria-hidden="true" class="absolute -right-8 -bottom-8 hidden w-64 items-center gap-3 rounded-2xl bg-white p-3 shadow-lift ring-1 ring-ink-100 lg:flex">
        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-gradient-to-br from-brand-500 to-accent-500 text-white"><x-lucide-folder-check class="size-5" /></span>
        <span class="min-w-0">
            <span class="block text-sm font-bold text-ink-900">Recording saved</span>
            <span class="block truncate text-xs text-ink-500">"Q4 kick-off" is on your computer</span>
        </span>
    </div>
</figure>
