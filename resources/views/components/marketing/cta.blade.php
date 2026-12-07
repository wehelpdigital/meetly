@props([
    'title' => 'Your next meeting can look like a show.',
    'lead' => 'Start free in under a minute. No card, no download. Your guests join from a link.',
])
{{-- The closing call to action on every marketing page. --}}
<section class="px-4 pb-20 sm:px-6 sm:pb-28 lg:px-8">
    <div class="relative isolate mx-auto max-w-7xl overflow-hidden rounded-[2rem] bg-ink-950 px-6 py-16 text-center shadow-lift sm:px-12 sm:py-20">
        <div aria-hidden="true" class="absolute -top-32 -left-24 -z-10 size-[28rem] rounded-full bg-brand-600/45 blur-3xl"></div>
        <div aria-hidden="true" class="absolute -right-24 -bottom-40 -z-10 size-[26rem] rounded-full bg-accent-500/30 blur-3xl"></div>
        <div aria-hidden="true" class="absolute inset-0 -z-10 bg-[linear-gradient(rgb(255_255_255/0.04)_1px,transparent_1px),linear-gradient(90deg,rgb(255_255_255/0.04)_1px,transparent_1px)] bg-[size:44px_44px] [mask-image:radial-gradient(ellipse_at_center,black,transparent_75%)]"></div>
        <x-brand.mark size="size-14" class="mx-auto drop-shadow-[0_10px_30px_rgb(110_91_255/0.6)]" />
        <h2 class="mx-auto mt-6 max-w-2xl text-3xl leading-tight font-extrabold tracking-tight text-balance text-white sm:text-5xl">{{ $title }}</h2>
        <p class="mx-auto mt-4 max-w-xl text-base leading-7 text-ink-300 sm:text-lg">{{ $lead }}</p>
        <div class="mt-9 flex flex-col justify-center gap-3 sm:flex-row">
            @auth
                <a href="{{ route('dashboard') }}" class="btn btn-lg btn-primary">Open your dashboard <x-lucide-arrow-right class="size-5" /></a>
            @else
                <a href="{{ route('register') }}" class="btn btn-lg btn-primary">Start free <x-lucide-arrow-right class="size-5" /></a>
            @endauth
            @if (request()->routeIs('pricing'))
                <a href="{{ route('contact') }}" class="btn btn-lg bg-white/10 text-white ring-1 ring-white/20 hover:bg-white/15">Talk to us</a>
            @else
                <a href="{{ route('pricing') }}" class="btn btn-lg bg-white/10 text-white ring-1 ring-white/20 hover:bg-white/15">See pricing</a>
            @endif
        </div>
        <ul class="mx-auto mt-8 flex max-w-2xl flex-wrap justify-center gap-x-6 gap-y-2 text-sm text-ink-300">
            <li class="flex items-center gap-2"><x-lucide-check class="size-4 text-emerald-400" /> Free plan, no card</li>
            <li class="flex items-center gap-2"><x-lucide-check class="size-4 text-emerald-400" /> Prices in pesos</li>
            <li class="flex items-center gap-2"><x-lucide-check class="size-4 text-emerald-400" /> GCash or PayPal</li>
        </ul>
    </div>
</section>
