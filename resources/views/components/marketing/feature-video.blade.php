@props(['name', 'label'])
{{--
    A short, silent screen video of LemonJuice in use (public/videos/features/<name>.mp4 + <name>.jpg poster),
    in a window frame. It loads only when it scrolls into view, plays while it is on screen and stops
    when it leaves; people who ask for less motion get the poster and a play button instead. When the
    video file is missing, the slot (a picture or mock-up) shows in its place.
--}}
@php
    $video = 'videos/features/' . $name . '.mp4';
    $poster = 'videos/features/' . $name . '.jpg';
    $hasVideo = is_file(public_path($video));
    $version = $hasVideo ? filemtime(public_path($video)) : 0;
@endphp
@if ($hasVideo)
    <figure {{ $attributes->merge(['class' => 'overflow-hidden rounded-3xl bg-ink-950 shadow-lift ring-1 ring-ink-950/10']) }}
        x-data="{ playing: false, still: window.matchMedia('(prefers-reduced-motion: reduce)').matches, play() { this.$refs.video.play().then(() => this.playing = true).catch(() => {}); }, stop() { this.$refs.video.pause(); this.playing = false; } }"
        x-intersect:enter.threshold.30="still || play()"
        x-intersect:leave.threshold.30="stop()">
        <div class="flex items-center gap-1.5 border-b border-white/10 px-4 py-2.5" aria-hidden="true">
            <span class="size-2.5 rounded-full bg-accent-500"></span>
            <span class="size-2.5 rounded-full bg-lemon-400"></span>
            <span class="size-2.5 rounded-full bg-brand-500"></span>
            <span class="ml-3 truncate rounded-full bg-white/10 px-3 py-0.5 text-[11px] font-semibold text-ink-300">{{ $label }}</span>
        </div>
        <div class="relative">
            <video x-ref="video" class="block aspect-[16/10] w-full bg-ink-900 object-cover" width="960" height="600"
                muted loop playsinline preload="none" poster="{{ asset($poster) }}?v={{ $version }}" aria-label="{{ $label }}">
                <source src="{{ asset($video) }}?v={{ $version }}" type="video/mp4">
            </video>
            <button type="button" x-on:click="playing ? (still = true, stop()) : (still = false, play())"
                class="absolute right-3 bottom-3 grid size-9 place-items-center rounded-full bg-ink-950/70 text-white ring-1 ring-white/20 backdrop-blur transition hover:bg-ink-950"
                x-bind:aria-label="playing ? 'Pause the video' : 'Play the video'">
                <x-lucide-pause class="size-4" x-show="playing" x-cloak />
                <x-lucide-play class="size-4" x-show="!playing" />
            </button>
        </div>
    </figure>
@else
    {{ $slot }}
@endif
