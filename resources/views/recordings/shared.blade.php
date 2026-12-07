{{--
    A recording's share page (SharedRecordingController@show): no login, no app
    chrome. $embed: only the player, for an iframe. $missing: the link is old,
    sharing is off, or the recording was deleted (a 404). Search engines are
    told to stay away unless the owner turned "Show in search engines" on.
--}}
@php
    use App\Http\Controllers\Recordings\SharedRecordingController;
    use Illuminate\Support\Str;
    $clock = function ($sec) {
        $sec = max(0, (int) floor((float) $sec));
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);
        $s = $sec % 60;

        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
    };
    if (! $missing) {
        $summary = (string) ($notes['summary'] ?? $about);
        $description = Str::limit($summary !== '' ? $summary : 'A recording '.($host ? 'shared by '.$host : 'shared').' on Meetly'.($date ? ', '.$date : '').'.', 200);
        $schema = $indexable ? [[
            '@type' => 'VideoObject',
            'name' => $rec->title,
            'description' => $description,
            'thumbnailUrl' => $posterUrl ? [$posterUrl] : [asset('brand/og-image.png')],
            'uploadDate' => optional($rec->startedAt())->toIso8601String() ?: optional($rec->created_at)->toIso8601String(),
            'duration' => 'PT'.max(1, (int) round($lengthSec)).'S',
            'contentUrl' => $videoUrl,
            'embedUrl' => $pageUrl.'?embed=1',
        ]] : [];
    }
@endphp
<!DOCTYPE html>
<html lang="en-PH" class="h-full {{ ! $missing && $embed ? 'bg-black' : 'bg-ink-50' }}">
<head>
    @include('partials.head')
    @if ($missing)
        <x-seo title="Recording not available" noindex />
    @else
        <x-seo :title="$rec->title" :description="$description" :canonical="$pageUrl" :image="$posterUrl" type="video.other" :noindex="! $indexable" :schema="$schema" />
        <meta property="og:video" content="{{ $videoUrl }}">
        <meta property="og:video:type" content="video/mp4">
        @if ($width && $height)
            <meta property="og:video:width" content="{{ $width }}">
            <meta property="og:video:height" content="{{ $height }}">
        @endif
        @if ($lengthSec > 0)<meta property="video:duration" content="{{ (int) round($lengthSec) }}">@endif
    @endif
</head>
@if ($missing)
<body class="h-full">
    <main class="grid min-h-full place-items-center px-6 py-16 text-center">
        <div>
            <a href="{{ route('home') }}" class="inline-flex" aria-label="Meetly"><x-brand.logo size="size-9" text="text-2xl" /></a>
            <span class="mx-auto mt-10 grid size-16 place-items-center rounded-3xl bg-white text-ink-400 shadow-soft ring-1 ring-ink-100"><x-lucide-lock class="size-7" /></span>
            <h1 class="mt-6 text-2xl font-extrabold text-ink-900">This recording isn’t available</h1>
            <p class="mt-2 text-ink-600">The link may be old, or its owner stopped sharing it.</p>
            <a href="{{ route('home') }}" class="btn btn-primary mt-8">Go to Meetly</a>
        </div>
    </main>
</body>
@elseif ($embed)
<body class="h-full bg-black">
    <video src="{{ $videoUrl }}" controls playsinline preload="metadata" @if ($posterUrl) poster="{{ $posterUrl }}" @endif title="{{ $rec->title }}" class="fixed inset-0 size-full bg-black object-contain"></video>
</body>
@else
<body class="min-h-full">
    <header class="border-b border-ink-100 bg-white/85 backdrop-blur-xl">
        <div class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-4 px-4 sm:px-6">
            <a href="{{ route('home') }}" class="rounded-lg" aria-label="Meetly"><x-brand.logo size="size-8" text="text-xl" /></a>
            <a href="{{ route('register') }}" class="btn btn-primary btn-sm">Try Meetly free</a>
        </div>
    </header>

    <main class="mx-auto max-w-6xl px-4 pt-6 pb-16 sm:px-6 lg:pt-10">
        <div class="overflow-hidden rounded-3xl bg-black shadow-lift">
            <video id="shared-video" src="{{ $videoUrl }}" controls playsinline preload="metadata" @if ($posterUrl) poster="{{ $posterUrl }}" @endif class="block aspect-video max-h-[75vh] w-full bg-black object-contain"></video>
        </div>

        <div class="mt-6 lg:mt-8">
            @if ($meeting)<p class="eyebrow">{{ $meeting }}</p>@endif
            <h1 class="mt-3 text-2xl font-extrabold tracking-tight text-ink-900 sm:text-4xl">{{ $rec->title }}</h1>
            <p class="mt-2 text-sm text-ink-500">
                @if ($host)Shared by <span class="font-semibold text-ink-700">{{ $host }}</span> · @endif{{ $date }}@if ($lengthSec > 0) · {{ SharedRecordingController::length($lengthSec) }}@endif
            </p>
        </div>

        <div class="mt-8 grid gap-6 lg:grid-cols-3">
            <div class="space-y-6 lg:col-span-2">
                @if ($about !== '')
                    <section class="card p-6">
                        <h2 class="text-lg font-bold text-ink-900">About this recording</h2>
                        <p class="mt-3 leading-7 whitespace-pre-line text-ink-700">{{ $about }}</p>
                    </section>
                @endif
                @if (! empty($notes['takeaways']))
                    <section class="card p-6">
                        <h2 class="text-lg font-bold text-ink-900">Key takeaways</h2>
                        <ul class="mt-3 space-y-2">
                            @foreach ((array) $notes['takeaways'] as $point)
                                <li class="flex gap-3 text-ink-700"><x-lucide-circle-check class="mt-1 size-4 shrink-0 text-brand-600" /><span>{{ $point }}</span></li>
                            @endforeach
                        </ul>
                    </section>
                @endif
                @if (! empty($notes['quotes']))
                    <section class="card p-6">
                        <h2 class="text-lg font-bold text-ink-900">Quotes</h2>
                        <div class="mt-3 space-y-4">
                            @foreach ((array) $notes['quotes'] as $q)
                                <blockquote class="border-l-4 border-accent-500 pl-4">
                                    <p class="text-ink-900">“{{ $q['text'] ?? '' }}”</p>
                                    <footer class="mt-1 text-sm text-ink-500">
                                        {{ $q['speaker'] ?? '' }}
                                        @if (isset($q['t']) && $q['t'] !== null)· <button type="button" data-t="{{ $q['t'] }}" class="font-semibold text-brand-700 hover:underline">{{ $clock($q['t']) }}</button>@endif
                                    </footer>
                                </blockquote>
                            @endforeach
                        </div>
                    </section>
                @endif
                @if ($transcript)
                    <section class="card p-6" x-data="{ open: false }">
                        <button type="button" class="flex w-full items-center justify-between gap-3 text-left" x-on:click="open = !open" :aria-expanded="open">
                            <span class="text-lg font-bold text-ink-900">Transcript</span>
                            <x-lucide-chevron-down class="size-5 text-ink-400 transition" ::class="open && 'rotate-180'" />
                        </button>
                        <div x-show="open" x-collapse x-cloak>
                            <div class="mt-4 max-h-[70vh] space-y-1 overflow-y-auto pr-1">
                                @foreach ($transcript as $seg)
                                    <div class="grid grid-cols-[3.5rem_minmax(0,1fr)] gap-3 py-1">
                                        <button type="button" data-t="{{ $seg['s'] ?? 0 }}" class="self-start text-left text-sm font-semibold text-brand-700 tabular-nums hover:underline">{{ $clock($seg['s'] ?? 0) }}</button>
                                        <p class="text-ink-700">@if (! empty($seg['speaker']))<span class="mr-1.5 font-bold text-ink-900">{{ $seg['speaker'] }}</span>@endif{{ $seg['text'] ?? '' }}</p>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </section>
                @endif
                @if ($about === '' && empty($notes['takeaways']) && empty($notes['quotes']) && ! $transcript)
                    <section class="card p-6 text-ink-600">Press play to watch the recording.</section>
                @endif
            </div>
            <aside class="space-y-6">
                @if (! empty($notes['chapters']))
                    <section class="card p-6">
                        <h2 class="text-lg font-bold text-ink-900">Chapters</h2>
                        <ol class="mt-3 divide-y divide-ink-100">
                            @foreach ((array) $notes['chapters'] as $c)
                                <li><button type="button" data-t="{{ $c['t'] ?? 0 }}" class="group flex w-full gap-3 py-2.5 text-left"><span class="min-w-12 font-semibold text-brand-700 tabular-nums group-hover:underline">{{ $clock($c['t'] ?? 0) }}</span><span class="text-ink-800">{{ $c['title'] ?? '' }}</span></button></li>
                            @endforeach
                        </ol>
                    </section>
                @endif
                @if (! empty($notes['tags']))
                    <section class="card p-6">
                        <h2 class="text-lg font-bold text-ink-900">Topics</h2>
                        <div class="mt-3 flex flex-wrap gap-2">
                            @foreach ((array) $notes['tags'] as $tag)
                                <x-ui.badge color="gray">{{ $tag }}</x-ui.badge>
                            @endforeach
                        </div>
                    </section>
                @endif
                <section class="rounded-3xl bg-gradient-to-br from-brand-600 to-brand-800 p-6 text-white shadow-glow">
                    <x-brand.mark size="size-10" />
                    <h2 class="mt-4 text-lg font-bold">Recorded with Meetly</h2>
                    <p class="mt-1 text-sm text-white/80">HD meetings with recording, transcripts and AI highlights. Free for up to 3 people.</p>
                    <a href="{{ route('register') }}" class="btn btn-white btn-sm mt-4">Start free</a>
                </section>
            </aside>
        </div>
    </main>

    <footer class="border-t border-ink-100 py-8 text-center text-sm text-ink-500">
        <a href="{{ route('home') }}" class="font-semibold text-ink-700 hover:text-brand-700">Meetly</a> · <a href="{{ route('privacy') }}" class="hover:text-ink-900">Privacy</a> · <a href="{{ route('terms') }}" class="hover:text-ink-900">Terms</a>
    </footer>

    <script>
        (function () {
            var video = document.getElementById('shared-video');
            document.addEventListener('click', function (e) {
                var el = e.target.closest('[data-t]');
                if (!el || !video) return;
                video.currentTime = parseFloat(el.getAttribute('data-t')) || 0;
                var p = video.play();
                if (p && p.catch) p.catch(function () {});
                video.scrollIntoView({ behavior: 'smooth', block: 'center' });
            });
        })();
    </script>
</body>
@endif
</html>
