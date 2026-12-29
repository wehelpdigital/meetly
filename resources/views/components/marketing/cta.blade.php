@props([
    'title' => 'Your next meeting can look like a show.',
    'lead' => 'Start free in under a minute. No card, no download. Your guests join from a link.',
])
{{-- The closing call to action on every marketing page. --}}
<section class="px-4 pb-20 sm:px-6 sm:pb-28 lg:px-8">
    <div class="reveal relative isolate mx-auto max-w-7xl overflow-hidden rounded-[2rem] bg-lemon-400 px-6 py-16 text-center shadow-lift sm:px-12 sm:py-20">
        <div aria-hidden="true" class="absolute -top-32 -left-24 -z-10 size-[28rem] rounded-full bg-lemon-200/80 blur-3xl"></div>
        <x-brand.slice class="absolute -right-16 -bottom-20 -z-10 size-64 rotate-12 opacity-90 motion-safe:animate-lemon sm:size-80" />
        <x-brand.slice class="absolute -top-14 -left-14 -z-10 hidden size-40 -rotate-12 opacity-70 motion-safe:animate-lemon motion-safe:[animation-direction:reverse] motion-safe:[animation-duration:30s,8s] sm:block" />
        <x-brand.mark size="size-14" class="mx-auto drop-shadow-[0_10px_24px_rgb(122_83_0/0.35)] motion-safe:animate-float" />
        <h2 class="mx-auto mt-6 max-w-2xl text-3xl leading-tight heading-display text-balance text-ink-950 sm:text-5xl">{{ $title }}</h2>
        <p class="mx-auto mt-4 max-w-xl text-base leading-7 text-ink-800 sm:text-lg">{{ $lead }}</p>
        <div class="mt-9 flex flex-col justify-center gap-3 sm:flex-row">
            @auth
                <a href="{{ route('dashboard') }}" class="btn btn-lg btn-dark">Open your dashboard <x-lucide-arrow-right class="size-5" /></a>
            @else
                <a href="{{ route('register') }}" class="btn btn-lg btn-dark">Start free <x-lucide-arrow-right class="size-5" /></a>
            @endauth
            @if (request()->routeIs('pricing'))
                <a href="{{ route('contact') }}" class="btn btn-lg bg-white/70 text-ink-950 ring-1 ring-ink-950/10 hover:bg-white">Talk to us</a>
            @else
                <a href="{{ route('pricing') }}" class="btn btn-lg bg-white/70 text-ink-950 ring-1 ring-ink-950/10 hover:bg-white">See pricing</a>
            @endif
        </div>
        <ul class="mx-auto mt-8 flex max-w-2xl flex-wrap justify-center gap-x-6 gap-y-2 text-sm font-medium text-ink-900">
            <li class="flex items-center gap-2"><x-lucide-check class="size-4 text-brand-800" /> Free plan, no card</li>
            <li class="flex items-center gap-2"><x-lucide-check class="size-4 text-brand-800" /> Prices in {{ \App\Support\Currency::words() }}</li>
            <li class="flex items-center gap-2"><x-lucide-check class="size-4 text-brand-800" /> Nothing to install</li>
        </ul>
    </div>
</section>
