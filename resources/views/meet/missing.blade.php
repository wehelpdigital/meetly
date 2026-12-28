{{-- /m/{code} that is not (or no longer) a meeting, or whose host's account is on hold: a small page of its own, dark like the
     meeting room in every look (the body is dark too: the page's base style would paint it cream). --}}
@php
    $suspended = ($reason ?? 'missing') === 'suspended';
@endphp
<!DOCTYPE html>
<html lang="en-PH" class="h-full bg-ink-950">
<head>
    @include('partials.head')
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $suspended ? 'Meeting unavailable' : 'Meeting not found' }} · LemonJuice.io</title>
</head>
<body class="flex min-h-full items-center justify-center bg-ink-950 p-4 text-white">
    <div class="pointer-events-none fixed -top-40 left-1/2 size-[40rem] -translate-x-1/2 rounded-full bg-brand-600/25 blur-3xl"></div>
    <main class="relative w-full max-w-md rounded-3xl bg-white/5 p-8 text-center ring-1 ring-white/10 backdrop-blur sm:p-10">
        <a href="{{ url('/') }}" class="inline-flex" aria-label="LemonJuice home"><x-brand.logo dark size="size-9" text="text-2xl" /></a>
        <span class="mx-auto mt-8 grid size-16 place-items-center rounded-3xl bg-white/10 text-accent-400 ring-1 ring-white/15">
            @if ($suspended)<x-lucide-shield-alert class="size-8" />@else<x-lucide-video-off class="size-8" />@endif
        </span>
        @if ($suspended)
            <h1 class="mt-5 text-2xl font-extrabold tracking-tight">This meeting can't start right now</h1>
            <p class="mt-2 text-white/70">The host's account is on hold. Ask the host to get in touch with LemonJuice support.</p>
        @else
            <h1 class="mt-5 text-2xl font-extrabold tracking-tight">This meeting link doesn't work</h1>
            <p class="mt-2 text-white/70">The host may have deleted this meeting or sent a new link. Ask them for the current link and open it again.</p>
        @endif
        <div class="mt-8 flex flex-col gap-2 sm:flex-row sm:justify-center">
            <a href="{{ route('join') }}" class="btn btn-primary">Enter a code</a>
            <button type="button" class="btn bg-white/10 text-white ring-1 ring-white/15 hover:bg-white/15" onclick="location.reload()"><x-lucide-refresh-cw class="size-4" /> Try again</button>
        </div>
    </main>
</body>
</html>
