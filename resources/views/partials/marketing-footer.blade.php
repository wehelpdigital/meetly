<footer class="bg-ink-950 text-ink-300">
    <div class="container-page grid grid-cols-2 gap-x-6 gap-y-10 py-16 md:grid-cols-4 lg:grid-cols-6">
        <div class="col-span-2 md:col-span-4 lg:col-span-2">
            <x-brand.logo dark />
            <p class="mt-4 max-w-xs text-sm leading-6 text-ink-300">Zoom-style meetings — better, cheaper, easier. HD video calls and webinars with a live studio and recording built in.</p>
            <p class="mt-6 text-xs text-ink-400">A Dragon Scale Web Company product · Made in the Philippines</p>
        </div>
        @foreach ([
            'Product' => [['Features', route('features')], ['Live Studio', route('studio')], ['Pricing', route('pricing')], ['Compare', route('compare')]],
            'Use cases' => [['Teams & remote work', route('use-cases') . '#teams'], ['Online classes', route('use-cases') . '#classes'], ['Coaches & consultants', route('use-cases') . '#coaches'], ['Podcasts & shows', route('use-cases') . '#podcasts'], ['Churches & communities', route('use-cases') . '#communities'], ['Online sellers', route('use-cases') . '#sellers']],
            'Company' => [['About', route('about')], ['Contact & support', route('contact')], ['Join a meeting', route('join')]],
            'Legal' => [['Privacy', route('privacy')], ['Terms', route('terms')], ['Refunds', route('refunds')]],
        ] as $heading => $items)
            <div>
                <h2 class="text-sm font-bold text-white">{{ $heading }}</h2>
                <ul class="mt-4 space-y-2.5 text-sm">
                    @foreach ($items as [$label, $href])
                        <li><a href="{{ $href }}" class="hover:text-white">{{ $label }}</a></li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>
    <div class="border-t border-white/10">
        <div class="container-page flex flex-col items-start justify-between gap-3 py-6 text-xs text-ink-400 sm:flex-row sm:items-center">
            <p>© {{ now()->year }} Meetly. All rights reserved.</p>
            <p>Prices in Philippine pesos (₱). Pay with GCash or PayPal.</p>
        </div>
    </div>
</footer>
