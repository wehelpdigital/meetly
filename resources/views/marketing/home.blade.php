@use('App\Support\Plans')
@php
    $free = $plans['free'];
    $starter = $plans['starter'];
    $perDay = Plans::money(ceil($starter['price'] / 30));
    $freeSize = (int) $pricing['freePeople'];
    $lowestCredit = min(array_column(\App\Support\Credits::tierTable(), 'price'));
    $webinarExample = \App\Support\Credits::estimate(50, 60);
@endphp
<x-layouts.marketing
    title="Meetly — Video Meeting App Philippines, Zoom Alternative"
    description="Zoom-style video meetings, better and cheaper: live studio effects, browser recording, an editor and AI clips. Free for 3 people. Pay with GCash or PayPal."
    :canonical="route('home')"
    :schema="$schema">

    {{-- Hero --}}
    <section class="relative isolate overflow-hidden">
        <div aria-hidden="true" class="absolute inset-0 -z-20 bg-gradient-to-b from-brand-50 via-white to-white"></div>
        <div aria-hidden="true" class="absolute inset-0 -z-10 bg-[radial-gradient(rgb(110_91_255/0.10)_1px,transparent_1px)] [mask-image:linear-gradient(to_bottom,black_20%,transparent_70%)] bg-[size:22px_22px]"></div>
        <div aria-hidden="true" class="absolute -top-40 left-1/2 -z-10 h-[36rem] w-[64rem] -translate-x-1/2 rounded-full bg-gradient-to-tr from-brand-300/40 via-brand-100/50 to-accent-200/40 blur-3xl"></div>

        <div class="container-page pt-10 pb-16 sm:pt-16 lg:pt-20 lg:pb-24">
            <div class="mx-auto max-w-4xl text-center">
                <a href="{{ route('studio') }}" class="group inline-flex items-center gap-2 rounded-full bg-white py-1 pr-3 pl-1 text-sm font-semibold text-ink-700 shadow-soft ring-1 ring-ink-100 hover:ring-brand-200">
                    <span class="flex items-center gap-1.5 rounded-full bg-accent-500 px-2.5 py-0.5 text-xs font-bold text-white"><span class="size-1.5 animate-pulse-dot rounded-full bg-white"></span> New</span>
                    Webinars, and a studio that replaces OBS
                    <x-lucide-arrow-right class="size-4 text-ink-400 transition group-hover:translate-x-0.5 group-hover:text-brand-600" />
                </a>
                <h1 class="mt-7 text-[2.6rem] leading-[1.04] font-extrabold tracking-[-0.035em] text-balance text-ink-900 sm:text-6xl lg:text-7xl">
                    Zoom-style meetings.
                    <span class="text-gradient block pb-1">Better, cheaper, easier.</span>
                </h1>
                <p class="mx-auto mt-6 max-w-2xl text-lg leading-8 text-pretty text-ink-600 sm:text-xl">
                    Meetly is the video meeting app made for the Philippines. Host HD calls with a live studio, record in your browser, then edit and share the best parts.
                    Free for up to {{ $free['maxParticipants'] }} people, {{ Plans::money($starter['price']) }}/month for up to {{ $starter['maxParticipants'] }}.
                </p>
                <div class="mt-9 flex flex-col justify-center gap-3 sm:flex-row">
                    @auth
                        <a href="{{ route('dashboard') }}" class="btn btn-lg btn-primary">Open your dashboard <x-lucide-arrow-right class="size-5" /></a>
                    @else
                        <a href="{{ route('register') }}" class="btn btn-lg btn-primary">Start free <x-lucide-arrow-right class="size-5" /></a>
                    @endauth
                    <a href="{{ route('pricing') }}" class="btn btn-lg btn-light">See pricing</a>
                </div>
                <ul class="mt-7 flex flex-wrap justify-center gap-x-6 gap-y-2 text-sm font-medium text-ink-600">
                    <li class="flex items-center gap-1.5"><x-lucide-circle-check class="size-4 text-emerald-600" /> No card needed</li>
                    <li class="flex items-center gap-1.5"><x-lucide-circle-check class="size-4 text-emerald-600" /> Guests join from a link</li>
                    <li class="flex items-center gap-1.5"><x-lucide-circle-check class="size-4 text-emerald-600" /> Pay with GCash or PayPal</li>
                </ul>
            </div>

            <div class="mx-auto mt-14 max-w-5xl sm:mt-16">
                <x-marketing.meeting-mockup priority />
            </div>
        </div>
    </section>

    {{-- Works on --}}
    <section class="border-y border-ink-100 bg-ink-50/50" aria-label="Where Meetly works">
        <div class="container-page flex flex-col items-center justify-between gap-5 py-7 text-sm font-semibold text-ink-600 md:flex-row">
            <p class="text-ink-500">Runs in the browser you already have</p>
            <ul class="flex flex-wrap items-center justify-center gap-x-8 gap-y-3">
                <li class="flex items-center gap-2"><x-lucide-smartphone class="size-5 text-brand-600" /> Phones</li>
                <li class="flex items-center gap-2"><x-lucide-tablet class="size-5 text-brand-600" /> Tablets</li>
                <li class="flex items-center gap-2"><x-lucide-laptop class="size-5 text-brand-600" /> Laptops & desktops</li>
                <li class="flex items-center gap-2"><x-lucide-globe class="size-5 text-brand-600" /> Chrome, Edge, Safari, Firefox</li>
            </ul>
        </div>
    </section>

    {{-- Why Meetly --}}
    <section class="py-20 sm:py-28" aria-labelledby="why-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Why Meetly" id="why-title"
                title="Everything you like about Zoom. <span class='text-gradient'>Plus a studio.</span>"
                lead="We kept what works: HD video, screen sharing and chat. Then we added what's missing: a live studio, an editor and AI clips, priced in pesos." />

            <div class="mt-14 grid grid-cols-1 gap-5 lg:grid-cols-3">
                <article class="group relative overflow-hidden rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8">
                    <span class="grid size-12 place-items-center rounded-2xl bg-brand-600 text-white shadow-glow"><x-lucide-wand-sparkles class="size-6" /></span>
                    <h3 class="mt-6 text-2xl font-extrabold tracking-tight text-ink-900">Better</h3>
                    <p class="mt-3 leading-7 text-ink-600">Every meeting has a live studio: layouts, lower thirds, banners, music and effects. The recording looks exactly like the meeting, and the built-in editor and AI clips turn it into something worth sharing.</p>
                    <a href="{{ route('studio') }}" class="mt-6 inline-flex items-center gap-1.5 text-sm font-bold text-brand-700 hover:gap-2.5">Meet the Live Studio <x-lucide-arrow-right class="size-4" /></a>
                </article>
                <article class="group relative overflow-hidden rounded-3xl bg-ink-950 p-7 text-white shadow-lift sm:p-8">
                    <div aria-hidden="true" class="absolute -top-20 -right-16 size-56 rounded-full bg-accent-500/30 blur-3xl"></div>
                    <span class="relative grid size-12 place-items-center rounded-2xl bg-accent-500 text-white"><x-lucide-coins class="size-6" /></span>
                    <h3 class="relative mt-6 text-2xl font-extrabold tracking-tight">Cheaper</h3>
                    <p class="relative mt-3 leading-7 text-ink-300">Free for up to {{ $free['maxParticipants'] }} people. {{ Plans::money($starter['price']) }} a month (about {{ $perDay }} a day) for meetings of up to {{ $starter['maxParticipants'] }}. Only the host needs a plan; guests join free. Pay with GCash or PayPal, and nothing renews by itself.</p>
                    <a href="{{ route('pricing') }}" class="relative mt-6 inline-flex items-center gap-1.5 text-sm font-bold text-accent-300 hover:gap-2.5">See all plans <x-lucide-arrow-right class="size-4" /></a>
                </article>
                <article class="group relative overflow-hidden rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8">
                    <span class="grid size-12 place-items-center rounded-2xl bg-emerald-500 text-white"><x-lucide-mouse-pointer-click class="size-6" /></span>
                    <h3 class="mt-6 text-2xl font-extrabold tracking-tight text-ink-900">Easier</h3>
                    <p class="mt-3 leading-7 text-ink-600">Your guests click a link and they're in. No app to install, no account to create. It works on the phone in their pocket, on a school tablet or on the office desktop.</p>
                    <a href="{{ route('features') }}" class="mt-6 inline-flex items-center gap-1.5 text-sm font-bold text-brand-700 hover:gap-2.5">See every feature <x-lucide-arrow-right class="size-4" /></a>
                </article>
            </div>
        </div>
    </section>

    {{-- Feature highlights (bento) --}}
    <section class="bg-ink-50/70 py-20 sm:py-28" aria-labelledby="features-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Features" id="features-title"
                title="One app for the meeting, the recording and the highlights"
                lead="Meet, go live with studio effects, record, cut it down and share it, without switching apps." />

            <div class="mt-14 grid grid-cols-1 gap-5 lg:grid-cols-6">
                {{-- Live Studio --}}
                <article class="relative overflow-hidden rounded-3xl bg-ink-950 p-7 text-white shadow-lift sm:p-9 lg:col-span-4">
                    <div aria-hidden="true" class="absolute -bottom-24 -left-20 size-72 rounded-full bg-brand-600/40 blur-3xl"></div>
                    <div class="relative grid grid-cols-1 gap-8 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] md:items-center">
                        <div>
                            <p class="flex items-center gap-2 text-sm font-bold text-brand-300"><x-lucide-wand-sparkles class="size-4" /> Live Studio</p>
                            <h3 class="mt-3 text-2xl font-extrabold tracking-tight sm:text-3xl">Replace OBS, right in the call</h3>
                            <p class="mt-3 leading-7 text-ink-300">Scenes, sources, layers and an audio mixer inside the meeting. No streaming software, no virtual camera. Everything is recorded exactly as you see it.</p>
                            <ul class="mt-5 flex flex-wrap gap-2 text-xs font-semibold">
                                @foreach (['Scenes with cut & fade', 'Cameras & screens anywhere', 'Images, logos & overlays', 'Text & lower thirds', 'Video clips', 'Layers', 'Audio mixer', 'Branding kit', 'Scene templates', 'Soundboard & music'] as $chip)
                                    <li class="rounded-full bg-white/10 px-3 py-1.5 ring-1 ring-white/15">{{ $chip }}</li>
                                @endforeach
                            </ul>
                        </div>
                        <div class="relative overflow-hidden rounded-2xl ring-1 ring-white/10">
                            <x-marketing.photo src="images/marketing/podcast-two-hosts.webp" alt="Two podcast hosts recording a show with studio microphones" sizes="(min-width: 1024px) 380px, 90vw" class="aspect-[4/3] w-full" />
                            <div class="absolute bottom-3 left-3 flex overflow-hidden rounded-lg shadow-lg">
                                <span class="w-1.5 bg-accent-500"></span>
                                <div class="bg-gradient-to-r from-brand-700 to-brand-500 px-3 py-1.5">
                                    <p class="text-xs font-extrabold">Ep. 12 · Kwentuhan</p>
                                    <p class="text-[10px] font-semibold text-brand-100">Live with Bea & Carla</p>
                                </div>
                            </div>
                            <span class="absolute top-3 right-3 flex items-center gap-1.5 rounded-full bg-accent-500 px-2 py-0.5 text-[10px] font-extrabold tracking-wider"><span class="size-1.5 animate-pulse-dot rounded-full bg-white"></span> REC</span>
                        </div>
                    </div>
                </article>

                {{-- HD meetings --}}
                <article class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8 lg:col-span-2">
                    <span class="grid size-11 place-items-center rounded-2xl bg-brand-50 text-brand-700 ring-1 ring-brand-100"><x-lucide-video class="size-5" /></span>
                    <h3 class="mt-5 text-xl font-extrabold tracking-tight text-ink-900">HD meetings</h3>
                    <p class="mt-2 leading-7 text-ink-600">Crisp video for up to {{ $pricing['maxPeople'] }} people, with all the basics built in.</p>
                    <ul class="mt-5 space-y-2.5 text-sm font-medium text-ink-700">
                        @foreach ([['monitor-up', 'Screen sharing'], ['message-square', 'Chat'], ['smile', 'Reactions'], ['presentation', 'Present slides'], ['door-open', 'Waiting room for guests']] as [$icon, $label])
                            <li class="flex items-center gap-2.5"><x-dynamic-component :component="'lucide-' . $icon" class="size-4 text-brand-600" /> {{ $label }}</li>
                        @endforeach
                    </ul>
                </article>

                {{-- Recording --}}
                <article class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8 lg:col-span-2">
                    <span class="grid size-11 place-items-center rounded-2xl bg-accent-50 text-accent-600 ring-1 ring-accent-100"><x-lucide-circle-dot class="size-5" /></span>
                    <h3 class="mt-5 text-xl font-extrabold tracking-tight text-ink-900">Recording in the browser</h3>
                    <p class="mt-2 leading-7 text-ink-600">Press record and Meetly captures the stage exactly as everyone sees it, with every voice, the music and the effects. It is saved to your device as it records, so a closed tab costs you seconds, not the whole meeting.</p>
                </article>

                {{-- Editor --}}
                <article class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8 lg:col-span-4">
                    <div class="grid grid-cols-1 gap-6 md:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)] md:items-center">
                        <div>
                            <span class="grid size-11 place-items-center rounded-2xl bg-brand-50 text-brand-700 ring-1 ring-brand-100"><x-lucide-scissors class="size-5" /></span>
                            <h3 class="mt-5 text-xl font-extrabold tracking-tight text-ink-900">A built-in editor</h3>
                            <p class="mt-2 leading-7 text-ink-600">Split, move, trim and cut. Blur a face or a screen. Mute the part where someone forgot they were unmuted. Your original stays untouched.</p>
                        </div>
                        <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100" aria-hidden="true">
                            <div class="flex gap-1.5">
                                @foreach (['split' => 'Split', 'scissors' => 'Cut', 'crop' => 'Trim', 'scan-face' => 'Blur', 'volume-x' => 'Mute'] as $icon => $label)
                                    <span class="flex flex-1 flex-col items-center gap-1 rounded-lg bg-white py-2 text-[11px] font-semibold text-ink-700 ring-1 ring-ink-100 {{ $label === 'Blur' ? 'bg-brand-600! text-white! ring-brand-600!' : '' }}">
                                        <x-dynamic-component :component="'lucide-' . $icon" class="size-4" /> {{ $label }}
                                    </span>
                                @endforeach
                            </div>
                            <div class="relative mt-4 flex h-9 gap-1">
                                <span class="w-1/4 rounded-md bg-brand-300"></span>
                                <span class="w-[12%] rounded-md border-2 border-dashed border-accent-300 bg-accent-50"></span>
                                <span class="w-[35%] rounded-md bg-brand-400"></span>
                                <span class="flex-1 rounded-md bg-brand-300"></span>
                                <span class="absolute -top-1 -bottom-1 left-[45%] w-0.5 bg-accent-500"></span>
                            </div>
                            <div class="mt-1.5 flex h-6 items-end gap-[2px]">
                                @foreach ([4, 7, 10, 6, 12, 8, 14, 7, 5, 11, 15, 9, 6, 12, 9, 5, 14, 10, 7, 4, 9, 13, 8, 11, 6, 10, 14, 5, 7, 12, 9, 6, 10, 15, 8, 6] as $i => $h)
                                    <span class="flex-1 rounded-full {{ $i > 25 && $i < 31 ? 'bg-ink-200' : 'bg-emerald-500/70' }}" style="height: {{ $h * 1.5 }}px"></span>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </article>

                {{-- AI --}}
                <article class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8 lg:col-span-3">
                    <span class="grid size-11 place-items-center rounded-2xl bg-gradient-to-br from-brand-500 to-accent-500 text-white"><x-lucide-sparkles class="size-5" /></span>
                    <h3 class="mt-5 text-xl font-extrabold tracking-tight text-ink-900">AI transcripts & highlight clips</h3>
                    <p class="mt-2 leading-7 text-ink-600">Every recording can be transcribed, so you can search what was said. On Starter and up, AI picks the best moments and cuts them into short clips for reels.</p>
                    <div class="mt-5 space-y-2 rounded-2xl bg-ink-50 p-4 text-sm ring-1 ring-ink-100">
                        <p><span class="font-mono text-xs text-ink-400">04:12</span> <span class="font-bold text-ink-800">Marco:</span> <span class="text-ink-600">Sales grew in every region this quarter…</span></p>
                        <p class="rounded-lg bg-brand-50 px-2 py-1 ring-1 ring-brand-100"><span class="font-mono text-xs text-brand-500">06:40</span> <span class="font-bold text-ink-800">Joy:</span> <span class="text-ink-700">Our customers in Cebu asked for this!</span> <span class="ml-1 rounded bg-brand-600 px-1.5 py-0.5 text-[10px] font-bold text-white">Clip</span></p>
                    </div>
                </article>

                {{-- Share pages --}}
                <article class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8 lg:col-span-3">
                    <span class="grid size-11 place-items-center rounded-2xl bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100"><x-lucide-share-2 class="size-5" /></span>
                    <h3 class="mt-5 text-xl font-extrabold tracking-tight text-ink-900">Share pages</h3>
                    <p class="mt-2 leading-7 text-ink-600">Send a recording or a clip as a clean page with a player, instead of a huge file in a group chat.</p>
                    <div class="mt-5 flex items-center gap-2 rounded-2xl bg-ink-50 p-2 pl-4 ring-1 ring-ink-100">
                        <x-lucide-link class="size-4 shrink-0 text-ink-400" />
                        <span class="min-w-0 flex-1 truncate text-sm font-medium text-ink-700">meetly.ph/s/q4-kick-off-highlights</span>
                        <span class="btn btn-dark btn-sm shrink-0"><x-lucide-copy class="size-3.5" /> Copy</span>
                    </div>
                </article>
            </div>

            <div class="mt-10 text-center">
                <a href="{{ route('features') }}" class="btn btn-lg btn-light">Explore all features <x-lucide-arrow-right class="size-5" /></a>
            </div>
        </div>
    </section>

    {{-- Webinars --}}
    <section id="webinars" class="relative isolate overflow-hidden bg-ink-950 py-20 text-white sm:py-28" aria-labelledby="webinars-title">
        <div aria-hidden="true" class="absolute -top-32 -left-24 -z-10 size-[30rem] rounded-full bg-brand-600/30 blur-3xl"></div>
        <div aria-hidden="true" class="absolute -right-24 -bottom-40 -z-10 size-[26rem] rounded-full bg-accent-500/20 blur-3xl"></div>
        <div class="container-page grid grid-cols-1 gap-12 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] lg:items-center">
            <div>
                <x-marketing.section-heading dark align="left" eyebrow="Webinars" id="webinars-title"
                    title="Webinars without the monthly add-on"
                    lead="Speakers on stage, everyone else in the audience with chat, reactions and a raised hand. Free up to {{ $freeSize }} people on {{ $starter['name'] }}; bigger webinars use credits, so you only pay for the ones you run." />
                <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                    <a href="{{ route('pricing') }}#credits" class="btn btn-lg btn-white">See credit prices <x-lucide-arrow-right class="size-5" /></a>
                    <a href="{{ route('features') }}#webinars" class="btn btn-lg btn-ghost text-white! hover:bg-white/10!">How webinars work</a>
                </div>
            </div>
            <ul class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                @foreach ([
                    ['coins', 'Pay for what you use', 'A 1-hour webinar for 50 people uses ' . $webinarExample . ' credits (' . Plans::money(\App\Support\Credits::priceFor($webinarExample)) . '). Nothing to pay in months without one.'],
                    ['users', 'Free up to ' . $freeSize . ' people', 'Small webinars and meetings never use credits on ' . $starter['name'] . '.'],
                    ['hand', 'Raise hands, join the stage', 'See who wants to speak and invite them up with one click. Send them back to the audience when they are done.'],
                    ['message-square', 'An audience that talks back', 'Chat and reactions for everyone, without cameras and microphones getting in the way.'],
                ] as [$icon, $title, $text])
                    <li class="rounded-3xl bg-white/5 p-6 ring-1 ring-white/10">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-6 text-brand-300" />
                        <h3 class="mt-4 font-extrabold">{{ $title }}</h3>
                        <p class="mt-1.5 text-sm leading-6 text-ink-300">{{ $text }}</p>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    {{-- How it works --}}
    <section class="py-20 sm:py-28" aria-labelledby="how-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="How it works" id="how-title" title="From sign-up to your first meeting in a minute" />
            <ol class="relative mt-14 grid grid-cols-1 gap-6 md:grid-cols-3">
                <div aria-hidden="true" class="absolute top-8 right-[16%] left-[16%] hidden h-px bg-gradient-to-r from-brand-200 via-brand-400 to-brand-200 md:block"></div>
                @foreach ([
                    ['user-plus', 'Create your free account', 'Sign up with your e-mail. No card, nothing to download.'],
                    ['send', 'Start a meeting, share the link', 'Start now or schedule for later. Guests join from the link on any device.'],
                    ['clapperboard', 'Record, edit, share', 'Turn on the studio, hit record, then trim it in the editor and share a page or AI clips.'],
                ] as $i => [$icon, $title, $text])
                    <li class="relative rounded-3xl bg-white p-7 text-center shadow-soft ring-1 ring-ink-100">
                        <span class="relative mx-auto grid size-16 place-items-center rounded-2xl bg-gradient-to-br from-brand-500 to-brand-700 text-white shadow-glow">
                            <x-dynamic-component :component="'lucide-' . $icon" class="size-7" />
                            <span class="absolute -top-2 -right-2 grid size-7 place-items-center rounded-full bg-accent-500 text-xs font-extrabold text-white ring-4 ring-white">{{ $i + 1 }}</span>
                        </span>
                        <h3 class="mt-6 text-lg font-extrabold text-ink-900">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    {{-- Compare teaser --}}
    <section class="bg-ink-950 py-20 text-white sm:py-28" aria-labelledby="compare-title">
        <div class="container-page grid grid-cols-1 gap-12 lg:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)] lg:items-center">
            <div>
                <x-marketing.section-heading dark align="left" eyebrow="Compare" id="compare-title"
                    title="A fair look at Meetly vs Zoom and Google Meet"
                    lead="Zoom and Meet are great tools. Meetly is cheaper for small groups in the Philippines and does more with your recordings. Here is how the free and starter plans compare." />
                <a href="{{ route('compare') }}" class="btn btn-lg btn-white mt-8">See the full comparison <x-lucide-arrow-right class="size-5" /></a>
            </div>
            <div class="overflow-x-auto rounded-3xl bg-white/5 ring-1 ring-white/10">
                <table class="w-full min-w-[34rem] text-left text-sm">
                    <caption class="sr-only">Meetly compared with Zoom and Google Meet</caption>
                    <thead>
                        <tr class="border-b border-white/10 text-xs tracking-wide text-ink-300 uppercase">
                            <th scope="col" class="px-5 py-4 font-bold"><span class="sr-only">Feature</span></th>
                            <th scope="col" class="bg-brand-600/20 px-5 py-4 font-extrabold text-white">Meetly</th>
                            <th scope="col" class="px-5 py-4 font-bold">Zoom</th>
                            <th scope="col" class="px-5 py-4 font-bold">Google Meet</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-white/10 text-ink-200">
                        <tr>
                            <th scope="row" class="px-5 py-4 font-semibold text-white">Free group meetings</th>
                            <td class="bg-brand-600/10 px-5 py-4">{{ $free['maxParticipants'] }} people, {{ Plans::minutesLabel($free['maxMeetingMinutes']) }}</td>
                            <td class="px-5 py-4">100 people, 40 min</td>
                            <td class="px-5 py-4">100 people, 60 min (3+ people)</td>
                        </tr>
                        <tr>
                            <th scope="row" class="px-5 py-4 font-semibold text-white">Entry paid plan</th>
                            <td class="bg-brand-600/10 px-5 py-4"><span class="font-bold text-white">{{ Plans::money($starter['price']) }}/month</span>, {{ $starter['maxParticipants'] }} people</td>
                            <td class="px-5 py-4">US$16.99/user/month, 100 people</td>
                            <td class="px-5 py-4">US$7/user/month (1-year plan), 100 people</td>
                        </tr>
                        <tr>
                            <th scope="row" class="px-5 py-4 font-semibold text-white">Recording on the entry plan</th>
                            <td class="bg-brand-600/10 px-5 py-4">Yes, in the browser</td>
                            <td class="px-5 py-4">Yes, 10 GB cloud</td>
                            <td class="px-5 py-4">No (Business Standard+)</td>
                        </tr>
                        <tr>
                            <th scope="row" class="px-5 py-4 font-semibold text-white">Studio effects in the call</th>
                            <td class="bg-brand-600/10 px-5 py-4">Scenes, layers, overlays, audio mixer</td>
                            <td class="px-5 py-4">Backgrounds, filters, Immersive View</td>
                            <td class="px-5 py-4">Backgrounds, blur, filters</td>
                        </tr>
                        <tr>
                            <th scope="row" class="px-5 py-4 font-semibold text-white">Edit recordings in the app</th>
                            <td class="bg-brand-600/10 px-5 py-4">Cut, move, blur, mute</td>
                            <td class="px-5 py-4">Trim cloud recordings</td>
                            <td class="px-5 py-4">Not documented</td>
                        </tr>
                        <tr>
                            <th scope="row" class="px-5 py-4 font-semibold text-white">Webinars</th>
                            <td class="bg-brand-600/10 px-5 py-4">Free up to {{ $freeSize }}; then credits, from {{ Plans::money($lowestCredit) }} per person-hour</td>
                            <td class="px-5 py-4">Separate plan, from US$89/month</td>
                            <td class="px-5 py-4">Live streaming on Enterprise editions</td>
                        </tr>
                    </tbody>
                </table>
                <p class="border-t border-white/10 px-5 py-3 text-xs text-ink-400">Competitor facts and list prices as checked on their own sites on 8 December 2026 (US$, per user); they may change. Sources on our <a href="{{ route('compare') }}#sources" class="underline hover:text-white">compare page</a>.</p>
            </div>
        </div>
    </section>

    {{-- Pricing teaser --}}
    <section class="py-20 sm:py-28" aria-labelledby="pricing-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Pricing" id="pricing-title"
                title="Simple prices, in pesos"
                lead="Start free. Upgrade when your meetings grow. Pay for a month or a year with GCash or PayPal. No auto-renewal, no surprises." />
            <x-marketing.plan-cards :plans="$plans" compact class="mt-14" />
            <div class="mx-auto mt-6 flex max-w-4xl flex-col items-start gap-4 rounded-3xl bg-ink-950 p-6 text-white shadow-lift sm:flex-row sm:items-center sm:justify-between sm:p-7">
                <div class="flex items-start gap-4">
                    <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-brand-600"><x-lucide-coins class="size-5" /></span>
                    <div>
                        <p class="font-extrabold">More than {{ $freeSize }} people? Add credits.</p>
                        <p class="mt-1 text-sm leading-6 text-ink-300">1 credit = 1 person for 1 hour, from {{ Plans::money($lowestCredit) }}. Meetings of up to {{ $freeSize }} stay unlimited on {{ $starter['name'] }}.</p>
                    </div>
                </div>
                <a href="{{ route('pricing') }}#credits" class="btn btn-white shrink-0">Work out the cost <x-lucide-arrow-right class="size-4" /></a>
            </div>
        </div>
    </section>

    {{-- Use cases --}}
    <section class="bg-ink-50/70 py-20 sm:py-28" aria-labelledby="uses-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Use cases" id="uses-title"
                title="Made for the way Filipinos meet"
                lead="Stand-ups, Zoom-style classes, coaching calls, podcasts, prayer meetings and live selling: one link, the same easy room." />
            <div class="mt-14 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ([
                    ['teams', 'Teams & remote work', 'Daily stand-ups, client calls and all-hands with recordings everyone can catch up on.', 'team-video-conference', 'A team in a modern office on a video call with a remote colleague'],
                    ['classes', 'Online classes & tutoring', 'Teach live, share your screen, record the lesson and send the replay to students who missed it.', 'online-class-student', 'A student taking notes during an online class with her teacher'],
                    ['coaches', 'Coaches & consultants', 'Run sessions that look professional and send clients a recap clip after every call.', 'coach-video-call-sofa', 'A coach talking to a group of clients on a laptop video call'],
                    ['podcasts', 'Podcasts & live shows', 'Record remote guests with lower thirds and music, then cut highlight reels for social media.', 'podcast-two-hosts', 'Two podcast hosts talking into studio microphones'],
                    ['communities', 'Churches & communities', 'Prayer meetings, Bible studies, choir practice and org meetings, with occasion packs for the season.', 'musician-recording-session', 'A woman playing guitar while recording a session with a camera'],
                    ['sellers', 'Online sellers', 'Show products face to face, answer buyers live and save the best moments as clips.', 'online-seller-team', 'Two online sellers checking an order beside their laptop'],
                ] as [$anchor, $title, $text, $img, $alt])
                    <a href="{{ route('use-cases') }}#{{ $anchor }}" class="group overflow-hidden rounded-3xl bg-white shadow-soft ring-1 ring-ink-100 transition hover:-translate-y-0.5 hover:shadow-lift">
                        <div class="aspect-[16/10] overflow-hidden">
                            <x-marketing.photo :src="'images/marketing/' . $img . '.webp'" :alt="$alt" sizes="(min-width: 1024px) 400px, (min-width: 640px) 50vw, 100vw" class="size-full transition duration-500 group-hover:scale-[1.03]" />
                        </div>
                        <div class="p-6">
                            <h3 class="flex items-center justify-between gap-3 text-lg font-extrabold text-ink-900">{{ $title }} <x-lucide-arrow-up-right class="size-5 shrink-0 text-ink-300 transition group-hover:text-brand-600" /></h3>
                            <p class="mt-2 text-sm leading-6 text-ink-600">{{ $text }}</p>
                        </div>
                    </a>
                @endforeach
            </div>
        </div>
    </section>

    <x-marketing.faq :items="$faqs" />

    <x-marketing.cta />
</x-layouts.marketing>
