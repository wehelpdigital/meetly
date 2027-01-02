{{-- A video its owner put online (VideoPageController@show, /v/{token}): the player, its title and the owner's brand,
     for anyone with the link. Never in search. The file comes from route('video.file'), which on the bucket sends the
     player to an address of the file there; Copy link and Embed are for passing it on. --}}
<x-layouts.guest-page :title="$title" :brand="$brand" width="max-w-4xl" :description="'Watch ' . $title . '.'">
    <x-slot:head>
        <meta property="og:title" content="{{ $title }}">
        <meta property="og:type" content="video.other">
        @if ($poster)<meta property="og:image" content="{{ $poster }}">@endif
    </x-slot:head>
    {{-- never taller than the window: the card (and the 16:9 player) gets narrower on a low window --}}
    <div class="card mx-auto max-w-[max(20rem,min(100%,calc((100dvh-16rem)*16/9)))] overflow-hidden p-0" x-data="{ embed: false, code: @js('<div style="position:relative;padding-top:56.25%"><iframe src="' . $embedUrl . '" title="' . e($title) . '" style="position:absolute;inset:0;width:100%;height:100%;border:0" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen></iframe></div>') }">
        <div class="bg-black">
            <video class="block aspect-video w-full bg-black" src="{{ $fileUrl }}" @if ($poster) poster="{{ $poster }}" @endif controls playsinline preload="metadata" data-online-video>
                Your browser can’t play this video.
            </video>
        </div>
        <div class="flex flex-col gap-4 p-5 sm:flex-row sm:items-start sm:justify-between sm:p-6 shorter:sm:py-5">
            <div class="min-w-0">
                <h1 class="text-xl font-extrabold tracking-tight text-ink-900 sm:text-2xl">{{ $title }}</h1>
                <p class="mt-1 text-sm text-ink-500">
                    @if ($media->durationMs){{ \App\Http\Controllers\Recordings\RecordingController::clock($media->durationMs / 1000) }} · @endif{{ $media->created_at?->timezone('Asia/Manila')->format('F j, Y') }}
                </p>
            </div>
            <div class="flex shrink-0 gap-2">
                <button type="button" class="btn btn-light btn-sm" x-on:click="Meetly.copy(@js($watchUrl), 'Link copied')"><x-lucide-link class="size-4" /> Copy link</button>
                <button type="button" class="btn btn-light btn-sm" x-on:click="embed = !embed" :aria-expanded="embed"><x-lucide-code class="size-4" /> Embed</button>
            </div>
        </div>
        <div x-show="embed" x-cloak class="border-t border-ink-100 p-5 sm:p-6">
            <label for="embed-code" class="field-label">Put it on your website</label>
            <textarea id="embed-code" rows="3" class="field font-mono text-xs" readonly x-text="code" x-on:focus="$el.select()"></textarea>
            <button type="button" class="btn btn-primary btn-sm mt-2" x-on:click="Meetly.copy(code, 'Embed code copied')"><x-lucide-copy class="size-4" /> Copy the code</button>
        </div>
    </div>
</x-layouts.guest-page>
