{{-- Join a meeting (/join, MeetRoomController@join): type the code (abc-defg-hjk, with or without dashes)
     or paste the whole link; a code that works goes straight to the room. The dark panel fills the window under the
     64px header, so the site footer starts below the fold instead of peeking in. --}}
<x-layouts.marketing title="Join a meeting" description="Join a LemonJuice meeting with its code or link. No download, no account needed." :canonical="route('join')">
    <section class="relative overflow-hidden bg-ink-950 text-white">
        <div class="pointer-events-none absolute -top-40 left-1/2 size-[44rem] -translate-x-1/2 rounded-full bg-brand-600/30 blur-3xl"></div>
        <div class="pointer-events-none absolute -right-24 bottom-0 size-80 rounded-full bg-accent-500/20 blur-3xl"></div>
        <div class="container-page relative flex min-h-[calc(100dvh-4rem)] flex-col items-center justify-center py-16 text-center sm:py-24 short:py-12 shorter:py-10">
            <span class="grid size-16 place-items-center rounded-3xl bg-white/10 ring-1 ring-white/20"><x-lucide-video class="size-8" /></span>
            <h1 class="mt-6 text-3xl heading-display sm:text-5xl">Join a meeting</h1>
            <p class="mt-3 max-w-md text-base text-white/75 sm:text-lg">Type the meeting code from your invite, or paste the whole link. No download, no account.</p>

            <form method="GET" action="{{ route('join') }}" class="mt-8 w-full max-w-md" novalidate>
                <label for="join-code" class="sr-only">Meeting code or link</label>
                <div class="flex flex-col gap-3 sm:flex-row">
                    <input id="join-code" name="code" value="{{ $typed }}" autocomplete="off" autocapitalize="none" spellcheck="false" required autofocus
                        class="block w-full rounded-2xl border-0 bg-white px-4 py-3.5 font-mono text-base text-ink-900 shadow-lift ring-1 ring-white/20 placeholder:font-sans placeholder:text-ink-400 focus:ring-2 focus:ring-accent-400 focus:outline-none {{ $error ? 'ring-2 ring-red-400' : '' }}"
                        placeholder="abc-defg-hjk or a meeting link" @if ($error) aria-invalid="true" aria-describedby="join-error" @endif>
                    <button type="submit" class="btn btn-accent btn-lg shrink-0">Join <x-lucide-arrow-right class="size-5" /></button>
                </div>
                @if ($error)
                    <p id="join-error" class="mt-3 flex items-start justify-center gap-2 text-sm font-semibold text-red-300" role="alert"><x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" /> {{ $error }}</p>
                @endif
            </form>

            <p class="mt-10 text-sm text-white/60">
                Hosting?
                @auth
                    <a href="{{ route('meetings.index') }}" class="font-semibold text-white hover:underline">Go to your meetings</a>
                @else
                    @php($free = \App\Support\Plans::get('free'))
                    <a href="{{ route('register') }}" class="font-semibold text-white hover:underline">Start free</a> — {{ \App\Support\Plans::peopleLabel((int) $free['maxParticipants']) }}, {{ \App\Support\Plans::monthlyLabel((int) $free['monthlyMinutes']) }}, studio and recording included.
                @endauth
            </p>
        </div>
    </section>
</x-layouts.marketing>
