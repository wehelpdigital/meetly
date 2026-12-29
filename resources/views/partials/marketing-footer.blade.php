{{-- A dark rounded block with the links, ending in the name written large --}}
<footer class="px-3 pb-3 sm:px-5 sm:pb-5">
    <div class="overflow-hidden rounded-[2rem] bg-ink-900 text-ink-300 sm:rounded-[2.5rem]">
        <div class="container-page grid grid-cols-2 gap-x-6 gap-y-10 pt-14 pb-10 md:grid-cols-4 lg:grid-cols-6">
            <div class="col-span-2 md:col-span-4 lg:col-span-2">
                <x-brand.logo dark />
                <p class="mt-4 max-w-xs text-sm leading-6 text-ink-300">Don’t create a meeting. Create everything. Meetings, webinars, live shows, videos and sounds, with a live studio built in.</p>
                <p class="mt-6 text-xs text-ink-400">A Dragon Scale Web Company product · Made in the Philippines</p>
            </div>
            @foreach ([
                'Product' => [['Features', route('features')], ['Live Studio', route('studio')], ['Pricing', route('pricing')], ['Compare', route('compare')]],
                'Use cases' => [['Teams & remote work', route('use-cases') . '#teams'], ['Online classes', route('use-cases') . '#classes'], ['Coaches & consultants', route('use-cases') . '#coaches'], ['Podcasts & shows', route('use-cases') . '#podcasts'], ['Churches & communities', route('use-cases') . '#communities'], ['Online sellers', route('use-cases') . '#sellers']],
                'Company' => [['About', route('about')], ['Contact & support', route('contact')], ['Join a meeting', route('join')]],
                'Legal' => [['Privacy', route('privacy')], ['Terms', route('terms')], ['Refunds', route('refunds')]],
            ] as $heading => $items)
                <div>
                    <h2 class="text-sm font-bold text-lemon-300">{{ $heading }}</h2>
                    <ul class="mt-4 space-y-2.5 text-sm">
                        @foreach ($items as [$label, $href])
                            <li><a href="{{ $href }}" class="hover:text-white">{{ $label }}</a></li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </div>
        {{-- the wordmark across the whole width: in SALTED LEMONS, its letters 0.025em apart as in x-brand.logo, it is about
             8.35em wide, so 11.6% of the box fills it. Its letters sit 0.04em below a 1em line, so a small margin keeps
             them off the row below --}}
        <div class="container-page @container" aria-hidden="true">
            <p class="mb-[0.06em] font-logo text-[11.6cqw] leading-none font-normal tracking-[0.025em] whitespace-nowrap text-ink-800 select-none">LemonJuice<span class="text-lemon-400/80">.io</span></p>
        </div>
        <div class="border-t border-white/10">
            <div class="container-page flex flex-col items-start justify-between gap-3 py-6 text-xs text-ink-400 sm:flex-row sm:items-center">
                <p>© {{ now()->year }} LemonJuice.io. All rights reserved.</p>
                <p>Prices in Philippine pesos (₱). Nothing renews by itself.</p>
            </div>
        </div>
    </div>
</footer>
