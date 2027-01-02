@props(['title' => null, 'description' => null, 'noindex' => false])
@php($starter = \App\Support\Plans::get('starter'))
<!DOCTYPE html>
<html lang="en-PH" @class(['dark' => \App\Support\Theme::isDark()]) data-theme="{{ \App\Support\Theme::choice() }}">
<head>
    @include('partials.head')
    <x-seo :title="$title" :description="$description" :noindex="$noindex" />
</head>
<body class="min-h-dvh bg-cream">
    {{-- one screen: on a computer the lemon card is exactly as tall as the window (it never makes the page scroll), and
         short:/shorter:/shortest: tighten the form's spacing on low windows (shortest: slimmer fields and buttons too), so the page scrolls only when a form is taller than
         the window, as on a small phone. corner: a line beside the logo (log in / sign up) --}}
    <div class="grid min-h-dvh lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)] lg:gap-3 lg:p-3">
        <div class="flex flex-col px-5 py-6 sm:px-10 lg:px-14 lg:py-5 short:py-4 shorter:py-2.5 shortest:py-2">
            <div class="flex items-center justify-between gap-3">
                <a href="{{ route('home') }}" class="rounded-lg" aria-label="LemonJuice.io home"><x-brand.logo /></a>
                @isset($corner)
                    <p class="text-right text-sm whitespace-nowrap text-ink-600">{{ $corner }}</p>
                @endisset
            </div>
            <div class="flex flex-1 items-center justify-center py-8 sm:py-10 short:py-5 shorter:py-2">
                <div class="w-full max-w-md shortest:[&_.btn-lg]:py-2 shortest:[&_.field]:py-2 shortest:[&_.field-label]:mb-1">
                    {{ $slot }}
                </div>
            </div>
            <p class="text-center text-xs text-ink-500 lg:text-left">
                © {{ now()->year }} LemonJuice.io · <a href="{{ route('privacy') }}" class="hover:text-ink-800">Privacy</a> · <a href="{{ route('terms') }}" class="hover:text-ink-800">Terms</a>
            </p>
        </div>
        {{-- a lemon card with the photo set in it, rounded, beside the form: the photo takes whatever height is left --}}
        <aside class="relative hidden overflow-hidden rounded-[2rem] bg-lemon-400 lg:sticky lg:top-3 lg:flex lg:h-[calc(100dvh-1.5rem)] lg:flex-col lg:self-start" aria-hidden="true">
            <div class="pointer-events-none absolute -top-24 -right-24 size-96 rounded-full bg-lemon-200/70 blur-2xl"></div>
            <div class="pointer-events-none absolute -bottom-32 -left-20 size-[28rem] rounded-full bg-lemon-500/60 blur-3xl"></div>
            <div class="relative shrink-0 px-12 pt-14 short:pt-9 shorter:pt-7">
                <span class="inline-flex items-center gap-2 rounded-full bg-ink-950 px-3 py-1 text-xs font-bold tracking-wide text-cream uppercase"><span class="live-dot"></span> Live Studio included</span>
                <p class="mt-5 max-w-2xl text-4xl leading-[1.08] font-extrabold tracking-tight text-balance text-ink-950 xl:text-5xl short:mt-4 short:text-3xl short:xl:text-4xl shorter:mt-3">Don’t create just a meeting.<br>Create everything.</p>
                <ul class="mt-6 space-y-2 text-[15px] font-medium text-ink-900 short:mt-4 short:space-y-1.5 shorter:mt-3">
                    <li class="flex items-center gap-2"><x-lucide-circle-check class="size-5 shrink-0 text-brand-700" /> Free for 1-on-1 calls — no card needed</li>
                    <li class="flex items-center gap-2"><x-lucide-circle-check class="size-5 shrink-0 text-brand-700" /> {{ \App\Support\Currency::price($starter) }}/month for meetings of up to {{ $starter['maxParticipants'] }}</li>
                    <li class="flex items-center gap-2"><x-lucide-circle-check class="size-5 shrink-0 text-brand-700" /> Record, edit and share — all in your browser</li>
                </ul>
            </div>
            <div class="relative min-h-0 flex-1 px-12 pt-10 short:pt-7 shorter:pt-6">
                <img src="{{ asset('images/auth/side.webp') }}" alt="" class="size-full rounded-t-3xl object-cover object-[50%_28%] shadow-lift ring-8 ring-white/40" loading="eager">
            </div>
        </aside>
    </div>
    <x-ui.toasts />
    <x-ui.confirm />
</body>
</html>
