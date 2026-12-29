@props(['title' => null, 'description' => null, 'noindex' => false])
@php($starter = \App\Support\Plans::get('starter'))
<!DOCTYPE html>
<html lang="en-PH" @class(['dark' => \App\Support\Theme::isDark()]) data-theme="{{ \App\Support\Theme::choice() }}">
<head>
    @include('partials.head')
    <x-seo :title="$title" :description="$description" :noindex="$noindex" />
</head>
<body class="min-h-screen bg-cream">
    <div class="grid min-h-screen lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)] lg:gap-3 lg:p-3">
        <div class="flex flex-col px-5 py-6 sm:px-10 lg:px-14">
            <a href="{{ route('home') }}" class="self-start rounded-lg" aria-label="LemonJuice.io home"><x-brand.logo /></a>
            <div class="flex flex-1 items-center justify-center py-10">
                <div class="w-full max-w-md">
                    {{ $slot }}
                </div>
            </div>
            <p class="text-center text-xs text-ink-500 lg:text-left">
                © {{ now()->year }} LemonJuice.io · <a href="{{ route('privacy') }}" class="hover:text-ink-800">Privacy</a> · <a href="{{ route('terms') }}" class="hover:text-ink-800">Terms</a>
            </p>
        </div>
        {{-- a lemon card with the photo set in it, rounded, beside the form --}}
        <aside class="relative hidden overflow-hidden rounded-[2rem] bg-lemon-400 lg:flex lg:flex-col" aria-hidden="true">
            <div class="pointer-events-none absolute -top-24 -right-24 size-96 rounded-full bg-lemon-200/70 blur-2xl"></div>
            <div class="pointer-events-none absolute -bottom-32 -left-20 size-[28rem] rounded-full bg-lemon-500/60 blur-3xl"></div>
            <div class="relative px-12 pt-14">
                <span class="inline-flex items-center gap-2 rounded-full bg-ink-950 px-3 py-1 text-xs font-bold tracking-wide text-cream uppercase"><span class="live-dot"></span> Live Studio included</span>
                <p class="mt-5 max-w-lg text-4xl leading-[1.08] font-extrabold tracking-tight text-balance text-ink-950 xl:text-5xl">Don’t create just a meeting.<br>Create everything.</p>
                <ul class="mt-6 space-y-2 text-[15px] font-medium text-ink-900">
                    <li class="flex items-center gap-2"><x-lucide-circle-check class="size-5 text-brand-700" /> Free for 1-on-1 calls — no card needed</li>
                    <li class="flex items-center gap-2"><x-lucide-circle-check class="size-5 text-brand-700" /> {{ \App\Support\Plans::money($starter['price']) }}/month for meetings of up to {{ $starter['maxParticipants'] }}</li>
                    <li class="flex items-center gap-2"><x-lucide-circle-check class="size-5 text-brand-700" /> Record, edit and share — all in your browser</li>
                </ul>
            </div>
            <div class="relative mt-auto px-12 pt-10">
                <img src="{{ asset('images/auth/side.webp') }}" alt="" class="aspect-[16/10] w-full rounded-t-3xl object-cover shadow-lift ring-8 ring-white/40" loading="eager">
            </div>
        </aside>
    </div>
    <x-ui.toasts />
    <x-ui.confirm />
</body>
</html>
