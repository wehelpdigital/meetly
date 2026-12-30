@use('App\Support\Currency')
<x-layouts.marketing
    title="About LemonJuice.io · Video Meetings Made in the Philippines"
    description="LemonJuice is a video meeting app with a live studio, webinars and recording, built in the Philippines by Dragon Scale Web Company. Fair prices in {{ Currency::words() }}."
    :canonical="route('about')"
    :schema="$schema">

    <x-marketing.page-hero crumb="About" eyebrow="About us"
        title="Video meetings, <span class='text-zest'>made in the Philippines</span>"
        lead="We are building the meeting app we always wanted: easy enough for anyone, good enough for a show, and priced for Filipino teams, teachers and communities." />

    <section class="pb-16 sm:pb-24">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div class="overflow-hidden rounded-3xl shadow-lift ring-1 ring-ink-100">
                <x-marketing.photo src="images/marketing/remote-work-cafe.webp" alt="A young woman working on her laptop in a cosy cafe" :eager="true" class="aspect-[4/3] w-full" />
            </div>
            <div class="prose-meetly max-w-none text-lg">
                <h2 class="!mt-0">Why LemonJuice exists</h2>
                <p>Filipinos meet online for everything: work, school, church, family and business. The big meeting apps are good, but they are priced in dollars, cut free meetings short, and leave you to find other software to make your recordings look good.</p>
                <p>LemonJuice grew out of the meeting room inside DS AXIS, the business software we build at <strong>Dragon Scale Web Company</strong>. We turned it into an app of its own, with a live studio, webinars, live streaming, selling on screen and a video editor in one place, priced in {{ Currency::words() }}.</p>
                <p>Don’t create just a meeting. Create everything. That is the whole idea.</p>
                <p>Until December 2026 the app was called Meetly. The name is new; your account, meetings and links are the same.</p>
            </div>
        </div>
    </section>

    <section class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="values-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="What we believe" id="values-title" title="How we run LemonJuice" />
            <div class="reveal-group mt-12 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['coins', 'Honest prices', 'Prices in ' . Currency::words() . ', a real free plan, and no auto-renewal. You pay for what you choose, when you choose.'],
                    ['signal', 'Built for real connections', 'Meetings that work on phones and everyday internet, not only on office fibre.'],
                    ['lock', 'Your recordings are yours', 'Recordings are saved on your own computer. LemonJuice never uploads them or keeps a copy.'],
                    ['scale', 'Fair comparisons', 'We tell you where other apps are stronger. The right tool matters more than a sale.'],
                ] as [$icon, $title, $text])
                    <div class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
                        <span class="grid size-11 place-items-center rounded-2xl bg-lemon-100 text-ink-900 ring-1 ring-lemon-200"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
                        <h3 class="mt-4 font-extrabold text-ink-900">{{ $title }}</h3>
                        <p class="mt-1.5 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    <section class="py-16 sm:py-24" aria-labelledby="facts-title">
        <div class="container-page grid grid-cols-1 gap-10 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)] lg:items-start">
            <div>
                <x-marketing.section-heading align="left" eyebrow="The company" id="facts-title" title="Who is behind LemonJuice"
                    lead="LemonJuice is a product of Dragon Scale Web Company, a Philippine software company. Payments go through our own billing system and are handled by our team." />
                <div class="mt-8 flex flex-wrap gap-3">
                    <a href="{{ route('contact') }}" class="btn btn-lg btn-primary">Contact us</a>
                    <a href="{{ route('features') }}" class="btn btn-lg btn-light">What LemonJuice does</a>
                </div>
            </div>
            <dl class="grid grid-cols-1 gap-px overflow-hidden rounded-3xl bg-ink-100 shadow-soft ring-1 ring-ink-100 sm:grid-cols-2">
                @foreach ([
                    ['Company', 'Dragon Scale Web Company'],
                    ['Based in', 'The Philippines'],
                    ['Product', 'LemonJuice.io, video meetings with a live studio'],
                    ['Plans', collect($plans)->pluck('name')->implode(' and ') . '; live streaming, products and pre-recorded webinars on the paid one'],
                    ['Prices', Currency::usd() ? 'In US dollars outside the Philippines, in pesos at home; nothing renews by itself' : 'In Philippine pesos; nothing renews by itself'],
                    ['Works on', 'Phones, tablets and computers, in the browser'],
                ] as [$term, $value])
                    <div class="bg-white p-6">
                        <dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">{{ $term }}</dt>
                        <dd class="mt-1.5 font-semibold text-ink-900">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </section>

    <x-marketing.cta />
</x-layouts.marketing>
