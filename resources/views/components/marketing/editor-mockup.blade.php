{{-- The built-in editor: preview with a blurred region, tool bar, and a timeline with a cut, a blur range and a muted part. --}}
<figure {{ $attributes->merge(['class' => 'relative']) }}>
    <figcaption class="sr-only">The Meetly editor: a recording preview with one area blurred, tools to split, trim, cut, move, blur and mute, and a timeline showing a removed part, a blur range and a muted range.</figcaption>
    <div class="overflow-hidden rounded-[1.4rem] bg-white shadow-lift ring-1 ring-ink-100">
        {{-- Title bar --}}
        <div class="flex items-center justify-between gap-3 border-b border-ink-100 px-4 py-3">
            <div class="flex min-w-0 items-center gap-2.5">
                <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-brand-50 text-brand-700"><x-lucide-clapperboard class="size-4" /></span>
                <div class="min-w-0">
                    <p class="truncate text-sm font-bold text-ink-900">Q4 kick-off · edited copy</p>
                    <p class="text-xs text-ink-500">12:48 → 10:57 after edits</p>
                </div>
            </div>
            <span class="btn btn-primary btn-sm shrink-0"><x-lucide-check class="size-3.5" /> Save copy</span>
        </div>

        <div class="grid grid-cols-1 gap-4 p-4 md:grid-cols-[minmax(0,1fr)_11rem]">
            {{-- Preview --}}
            <div class="relative aspect-video overflow-hidden rounded-xl bg-ink-900">
                <x-marketing.photo src="images/marketing/team-video-conference.webp" alt="A team meeting recording open in the Meetly editor" sizes="(min-width: 1024px) 460px, 90vw" class="absolute inset-0 size-full object-cover" />
                {{-- Blurred region over the screen on the wall --}}
                <div class="absolute top-[14%] left-[39%] h-[38%] w-[27%] rounded-md bg-white/10 ring-2 ring-brand-400 ring-offset-0 backdrop-blur-md">
                    <span class="absolute -top-6 left-0 rounded bg-brand-600 px-1.5 py-0.5 text-[10px] font-bold text-white">Blur · screen</span>
                </div>
                <div class="absolute inset-x-0 bottom-0 flex items-center gap-2 bg-gradient-to-t from-ink-950/80 to-transparent px-3 pt-6 pb-2 text-white">
                    <x-lucide-play class="size-4 fill-current" />
                    <span class="font-mono text-[11px] tabular-nums">04:12 / 10:57</span>
                </div>
            </div>
            {{-- Tools --}}
            <div class="grid grid-cols-3 gap-2 self-start md:grid-cols-2">
                @foreach ([['split', 'Split'], ['scissors', 'Cut'], ['crop', 'Trim'], ['move', 'Move'], ['scan-face', 'Blur'], ['volume-x', 'Mute']] as $k => [$icon, $label])
                    <span class="flex flex-col items-center gap-1 rounded-xl px-2 py-2.5 text-xs font-semibold ring-1 {{ $k === 4 ? 'bg-brand-600 text-white ring-brand-600' : 'bg-ink-50 text-ink-700 ring-ink-100' }}">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-4" /> {{ $label }}
                    </span>
                @endforeach
            </div>
        </div>

        {{-- Timeline --}}
        <div class="border-t border-ink-100 bg-ink-50/60 px-4 pt-3 pb-4">
            <div class="flex justify-between font-mono text-[10px] text-ink-400" aria-hidden="true">
                <span>00:00</span><span>03:00</span><span>06:00</span><span>09:00</span><span>12:48</span>
            </div>
            <div class="relative mt-2 space-y-2">
                {{-- Playhead --}}
                <div class="absolute top-0 -bottom-1 left-[33%] z-10 w-0.5 bg-accent-500">
                    <span class="absolute -top-1.5 -left-[5px] size-3 rotate-45 rounded-sm bg-accent-500"></span>
                </div>
                {{-- Video track --}}
                <div class="flex h-10 gap-1">
                    <div class="w-[22%] overflow-hidden rounded-md bg-brand-200 ring-1 ring-brand-300">
                        <div class="h-full w-full bg-[length:auto_100%] bg-repeat-x opacity-80" style="background-image: url('{{ asset('images/marketing/meet-presenter-sm.webp') }}')"></div>
                    </div>
                    <div class="flex w-[13%] items-center justify-center rounded-md border-2 border-dashed border-accent-300 bg-accent-50 text-[10px] font-bold text-accent-700">Cut</div>
                    <div class="w-[38%] overflow-hidden rounded-md bg-brand-200 ring-1 ring-brand-300">
                        <div class="h-full w-full bg-[length:auto_100%] bg-repeat-x opacity-80" style="background-image: url('{{ asset('images/marketing/meet-filipina-smiling-sm.webp') }}')"></div>
                    </div>
                    <div class="flex-1 overflow-hidden rounded-md bg-brand-200 ring-1 ring-brand-300">
                        <div class="h-full w-full bg-[length:auto_100%] bg-repeat-x opacity-80" style="background-image: url('{{ asset('images/marketing/meet-teacher-smiling-sm.webp') }}')"></div>
                    </div>
                </div>
                {{-- Blur range --}}
                <div class="relative h-5">
                    <div class="absolute left-[36%] h-full w-[24%] rounded bg-brand-600/90 px-1.5 text-[10px] leading-5 font-bold text-white">Blur · screen</div>
                </div>
                {{-- Audio track --}}
                <div class="relative flex h-9 items-center gap-[2px] overflow-hidden rounded-md bg-white px-1 ring-1 ring-ink-200" aria-hidden="true">
                    @foreach ([5, 8, 12, 7, 15, 10, 18, 9, 6, 14, 20, 11, 8, 16, 12, 7, 19, 13, 9, 5, 11, 17, 10, 14, 8, 12, 18, 6, 9, 15, 11, 7, 13, 20, 10, 8, 16, 12, 9, 14, 7, 11, 18, 10, 6, 13, 9, 15, 12, 8, 17, 11, 7, 14, 10, 19, 12, 8, 13, 9] as $i => $h)
                        <span class="w-full rounded-full {{ $i >= 44 && $i <= 51 ? 'bg-ink-200' : 'bg-emerald-500/70' }}" style="height: {{ $h * 1.25 }}px"></span>
                    @endforeach
                    <span class="absolute left-[73%] flex h-full w-[14%] items-center justify-center bg-[repeating-linear-gradient(135deg,rgb(255_92_77/0.14)_0_6px,transparent_6px_12px)] text-[10px] font-bold text-accent-700 ring-1 ring-accent-300 ring-inset">Muted</span>
                </div>
            </div>
        </div>
    </div>
</figure>
