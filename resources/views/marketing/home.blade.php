@use('App\Services\Meet\WebinarStage')
@use('App\Support\Currency')
@use('App\Support\Plans')
@use('App\Support\WebinarTime')
@php
    $free = $plans['free'];
    $starter = $plans['starter'];
    $perDay = Currency::money(Currency::roundUp(Currency::amount($starter) / 30));
    $offer = WebinarTime::offer();
@endphp
<x-layouts.marketing
    title="LemonJuice.io · Don’t create just a meeting. Create everything."
    description="Don’t create just a meeting. Create everything: meetings and webinars with a live studio, live streams, videos, AI clips, sounds and contacts. Start free."
    :canonical="route('home')"
    :schema="$schema">

    {{-- Hero --}}
    <section class="relative isolate overflow-hidden">
        <div aria-hidden="true" class="absolute inset-0 -z-20 bg-gradient-to-b from-lemon-100/70 via-cream to-cream"></div>
        <x-brand.slice class="absolute -top-24 -left-28 -z-10 size-72 rotate-12 opacity-90 motion-safe:animate-lemon sm:size-96 lg:-left-20" />
        <x-brand.slice class="absolute top-56 -right-24 -z-10 hidden size-56 -rotate-12 opacity-80 motion-safe:animate-lemon motion-safe:[animation-direction:reverse] motion-safe:[animation-duration:55s,11s] md:block lg:size-72" />
        <div aria-hidden="true" class="absolute inset-0 -z-10 bg-[radial-gradient(rgb(201_138_0/0.14)_1px,transparent_1px)] [mask-image:linear-gradient(to_bottom,black_20%,transparent_70%)] bg-[size:22px_22px]"></div>
        <div aria-hidden="true" class="absolute -top-40 left-1/2 -z-10 h-[36rem] w-[64rem] -translate-x-1/2 rounded-full bg-gradient-to-tr from-lemon-300/50 via-lemon-100/60 to-brand-100/50 blur-3xl"></div>

        <div class="container-page pt-10 pb-16 sm:pt-16 lg:pt-20 lg:pb-24">
            <div class="mx-auto max-w-4xl text-center">
                {{-- the pill above the headline: the claim, backed by the Compare page (prices and features, sourced) --}}
                <a href="{{ route('compare') }}" class="group inline-flex items-center gap-1.5 rounded-full bg-white py-1 pr-2.5 pl-1 text-xs font-semibold whitespace-nowrap text-ink-700 shadow-soft ring-1 ring-ink-100 motion-safe:animate-fade-up hover:ring-brand-200 sm:gap-2 sm:pr-3 sm:text-sm">
                    <span class="grid size-6 shrink-0 place-items-center rounded-full bg-lemon-300 text-ink-950 max-[359px]:hidden"><x-lucide-sparkles class="size-3.5" /></span>
                    <span><span class="max-sm:hidden">Just like</span><span class="sm:hidden">Like</span> Zoom or Meet, but better and cheaper</span>
                    <x-lucide-arrow-right class="size-4 shrink-0 text-ink-400 transition group-hover:translate-x-0.5 group-hover:text-brand-600" />
                </a>
                <h1 class="mt-7 text-[2.6rem] leading-[1.04] heading-display motion-safe:animate-fade-up motion-safe:[animation-delay:90ms] text-balance text-ink-900 sm:text-6xl lg:text-7xl">
                    Don’t create just a meeting.
                    <span class="block pb-1"><span class="text-zest">Create everything.</span></span>
                </h1>
                <p class="mx-auto mt-6 max-w-2xl text-lg leading-8 text-pretty text-ink-600 motion-safe:animate-fade-up motion-safe:[animation-delay:180ms] sm:text-xl">
                    A meeting is only where it starts. With LemonJuice you also make the show, the webinar, the live stream, the recording, the clips for Reels and TikTok, the slides, the sounds and a list of everyone who came, all in your browser.
                    Free to start, {{ Currency::price($starter) }}/month for up to {{ $starter['maxParticipants'] }} people.
                </p>
                <div class="mt-9 flex flex-col justify-center gap-3 motion-safe:animate-fade-up motion-safe:[animation-delay:270ms] sm:flex-row">
                    @auth
                        <a href="{{ route('dashboard') }}" class="btn btn-lg btn-primary">Open your dashboard <x-lucide-arrow-right class="size-5" /></a>
                    @else
                        <a href="{{ route('register') }}" class="btn btn-lg btn-primary">Start free <x-lucide-arrow-right class="size-5" /></a>
                    @endauth
                    <a href="{{ route('pricing') }}" class="btn btn-lg btn-light">See pricing</a>
                </div>
                <ul class="mt-7 flex flex-wrap justify-center gap-x-6 gap-y-2 text-sm font-medium text-ink-600 motion-safe:animate-fade-up motion-safe:[animation-delay:340ms]">
                    <li class="flex items-center gap-1.5"><x-lucide-circle-check class="size-4 text-brand-600" /> No card needed</li>
                    <li class="flex items-center gap-1.5"><x-lucide-circle-check class="size-4 text-brand-600" /> Guests join from a link</li>
                    <li class="flex items-center gap-1.5"><x-lucide-circle-check class="size-4 text-brand-600" /> Nothing to install</li>
                </ul>
            </div>

            <div class="mx-auto mt-14 max-w-5xl motion-safe:animate-fade-up motion-safe:[animation-delay:420ms] sm:mt-16">
                <x-marketing.meeting-mockup priority />
            </div>
        </div>
    </section>

    {{-- Works on --}}
    <section class="border-y border-lemon-200/70 bg-lemon-50" aria-label="Where LemonJuice works">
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

    {{-- Why LemonJuice --}}
    <section class="py-20 sm:py-28" aria-labelledby="why-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Why LemonJuice" id="why-title"
                title="The call ends. <span class='text-zest'>The creating doesn’t.</span>"
                lead="The show, the recording, the clips, the slides, the sounds and the people who came: made in one place, from the same link{{ Currency::usd() ? '' : ', priced in pesos' }}." />

            <div class="reveal-group mt-14 grid grid-cols-1 gap-5 lg:grid-cols-3">
                <article class="group relative overflow-hidden rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8">
                    <span class="grid size-12 place-items-center rounded-2xl bg-lemon-400 text-ink-950 shadow-glow"><x-lucide-wand-sparkles class="size-6" /></span>
                    <h3 class="mt-6 text-2xl font-extrabold tracking-tight text-ink-900">Create the show</h3>
                    <p class="mt-3 leading-7 text-ink-600">Every meeting has a live studio: scenes, lower thirds, banners, music and effects. Run it as a webinar, send it live to Facebook, YouTube and TikTok, and record it exactly as everyone sees it.</p>
                    <a href="{{ route('studio') }}" class="mt-6 inline-flex items-center gap-1.5 text-sm font-bold text-brand-700 hover:gap-2.5">Meet the Live Studio <x-lucide-arrow-right class="size-4" /></a>
                </article>
                <article class="group relative overflow-hidden rounded-3xl bg-ink-950 p-7 text-white shadow-lift sm:p-8">
                    <div aria-hidden="true" class="absolute -top-20 -right-16 size-56 rounded-full bg-lemon-400/25 blur-3xl"></div>
                    <span class="relative grid size-12 place-items-center rounded-2xl bg-accent-500 text-white"><x-lucide-scissors class="size-6" /></span>
                    <h3 class="relative mt-6 text-2xl font-extrabold tracking-tight">Create what comes after</h3>
                    <p class="relative mt-3 leading-7 text-ink-300">Turn the recording into a finished video and AI clips for Reels, Shorts and TikTok. Make slides, record your own sounds, and shrink any file to the size you need. Free to start; {{ Currency::price($starter) }} a month (about {{ $perDay }} a day) for {{ $starter['name'] }}.</p>
                    <a href="{{ route('features') }}#editor" class="relative mt-6 inline-flex items-center gap-1.5 text-sm font-bold text-accent-300 hover:gap-2.5">See the editors <x-lucide-arrow-right class="size-4" /></a>
                </article>
                <article class="group relative overflow-hidden rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8">
                    <span class="grid size-12 place-items-center rounded-2xl bg-brand-600 text-white"><x-lucide-contact-round class="size-6" /></span>
                    <h3 class="mt-6 text-2xl font-extrabold tracking-tight text-ink-900">Create a following</h3>
                    <p class="mt-3 leading-7 text-ink-600">Join forms, booking pages and products on screen bring people in. Everyone who signs up is saved as a contact, and you see who came, stayed and clicked. Guests just click a link: no app, no account.</p>
                    <a href="{{ route('features') }}" class="mt-6 inline-flex items-center gap-1.5 text-sm font-bold text-brand-700 hover:gap-2.5">See every feature <x-lucide-arrow-right class="size-4" /></a>
                </article>
            </div>
        </div>
    </section>

    {{-- Feature highlights (bento) --}}
    <section class="bg-ink-50/70 py-20 sm:py-28" aria-labelledby="features-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Features" id="features-title"
                title="Everything you create, in one app"
                lead="Meet, run webinars, go live, record, edit, and keep everyone who came, without switching apps." />

            <div class="reveal-group mt-14 grid grid-cols-1 gap-5 lg:grid-cols-6">
                {{-- Live Studio --}}
                <article class="relative overflow-hidden rounded-3xl bg-ink-950 p-7 text-white shadow-lift sm:p-9 lg:col-span-4">
                    <div aria-hidden="true" class="absolute -bottom-24 -left-20 size-72 rounded-full bg-lemon-400/25 blur-3xl"></div>
                    <div class="relative grid grid-cols-1 gap-8 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] md:items-center">
                        <div>
                            <p class="flex items-center gap-2 text-sm font-bold text-lemon-300"><x-lucide-wand-sparkles class="size-4" /> Live Studio</p>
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
                                <div class="bg-gradient-to-r from-brand-800 to-brand-600 px-3 py-1.5">
                                    <p class="text-xs font-extrabold">Ep. 12 · Kwentuhan</p>
                                    <p class="text-[10px] font-semibold text-lemon-100">Live with Bea & Carla</p>
                                </div>
                            </div>
                            <span class="absolute top-3 right-3 flex items-center gap-1.5 rounded-full bg-red-600 px-2 py-0.5 text-[10px] font-extrabold tracking-wider text-white"><span class="size-1.5 animate-pulse-dot rounded-full bg-white"></span> REC</span>
                        </div>
                    </div>
                </article>

                {{-- HD meetings --}}
                <article class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8 lg:col-span-2">
                    <span class="grid size-11 place-items-center rounded-2xl bg-lemon-100 text-ink-900 ring-1 ring-lemon-200"><x-lucide-video class="size-5" /></span>
                    <h3 class="mt-5 text-xl font-extrabold tracking-tight text-ink-900">HD meetings</h3>
                    <p class="mt-2 leading-7 text-ink-600">Crisp video for up to {{ $starter['maxParticipants'] }} people, with all the basics built in and no cut-off in the middle of a call.</p>
                    <ul class="mt-5 space-y-2.5 text-sm font-medium text-ink-700">
                        @foreach ([['monitor-up', 'Screen sharing'], ['mouse-pointer-click', 'Control a shared screen, with a yes'], ['split', 'Breakout rooms'], ['notebook-pen', 'AI meeting notes'], ['message-square', 'Chat and reactions'], ['presentation', 'Present slides'], ['door-open', 'Waiting room and one-click lock']] as [$icon, $label])
                            <li class="flex items-center gap-2.5"><x-dynamic-component :component="'lucide-' . $icon" class="size-4 text-brand-600" /> {{ $label }}</li>
                        @endforeach
                    </ul>
                </article>

                {{-- Recording --}}
                <article class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8 lg:col-span-4">
                    <div class="grid grid-cols-1 gap-6 md:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)] md:items-center">
                        <div>
                            <span class="grid size-11 place-items-center rounded-2xl bg-accent-50 text-accent-600 ring-1 ring-accent-100"><x-lucide-circle-dot class="size-5" /></span>
                            <h3 class="mt-5 text-xl font-extrabold tracking-tight text-ink-900">Recording in the browser</h3>
                            <p class="mt-2 leading-7 text-ink-600">Press record and LemonJuice captures the stage exactly as everyone sees it, with every voice, the music and the effects. It is written to a folder you choose on your computer as it records, so a closed tab costs you seconds, not the whole meeting. LemonJuice never uploads it.</p>
                        </div>
                        <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100" aria-hidden="true">
                            <p class="flex items-center gap-2 text-xs font-semibold text-ink-500"><x-lucide-folder-open class="size-4 text-brand-600" /> Videos › LemonJuice</p>
                            <ul class="mt-3 space-y-2">
                                @foreach ([['Q4 kick-off 14.05.mp4', '1 hr 12 min · 1.4 GB'], ['Kwentuhan ep. 12 19.30.mp4', '42 min · 860 MB']] as [$file, $meta])
                                    <li class="flex items-center gap-3 rounded-xl bg-white p-3 ring-1 ring-ink-100">
                                        <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-brand-50 text-brand-700"><x-lucide-file-video class="size-4" /></span>
                                        <span class="min-w-0 flex-1"><span class="block truncate text-sm font-bold text-ink-900">{{ $file }}</span><span class="block text-xs text-ink-500">{{ $meta }}</span></span>
                                        <x-lucide-circle-check class="size-5 shrink-0 text-brand-600" />
                                    </li>
                                @endforeach
                            </ul>
                            <p class="mt-3 text-xs font-semibold text-ink-500">Saved on your computer</p>
                        </div>
                    </div>
                </article>

                {{-- Sign-ups & bookings --}}
                <article class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8 lg:col-span-2">
                    <span class="grid size-11 place-items-center rounded-2xl bg-brand-50 text-brand-700 ring-1 ring-brand-100"><x-lucide-calendar-check class="size-5" /></span>
                    <h3 class="mt-5 text-xl font-extrabold tracking-tight text-ink-900">Sign-ups & bookings</h3>
                    <p class="mt-2 leading-7 text-ink-600">On every plan: your brand on the pages guests see, and the tools to fill a room.</p>
                    <ul class="mt-5 space-y-2.5 text-sm font-medium text-ink-700">
                        @foreach ([['palette', 'Your logo and colours'], ['clipboard-list', 'Join forms and reminders'], ['file-spreadsheet', 'Attendance export'], ['calendar-check', 'Booking pages']] as [$icon, $label])
                            <li class="flex items-center gap-2.5"><x-dynamic-component :component="'lucide-' . $icon" class="size-4 text-brand-600" /> {{ $label }}</li>
                        @endforeach
                    </ul>
                </article>

                {{-- Contacts & customer analytics --}}
                <article class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8 lg:col-span-3">
                    <span class="grid size-11 place-items-center rounded-2xl bg-lemon-100 text-ink-900 ring-1 ring-lemon-200"><x-lucide-contact-round class="size-5" /></span>
                    <h3 class="mt-5 text-xl font-extrabold tracking-tight text-ink-900">Contacts that fill themselves</h3>
                    <p class="mt-2 leading-7 text-ink-600">Everyone who signs up or books a call is saved with their form answers and a tag for the meeting they came to. See when each person joined and left and what they clicked; {{ $starter['name'] }} adds customer analytics.</p>
                    <ul class="mt-5 space-y-2.5 text-sm font-medium text-ink-700">
                        @foreach ([['tags', 'Tags by meeting, by themselves'], ['history', 'A timeline for every person'], ['chart-line', 'Customer analytics on ' . $starter['name']]] as [$icon, $label])
                            <li class="flex items-center gap-2.5"><x-dynamic-component :component="'lucide-' . $icon" class="size-4 text-brand-600" /> {{ $label }}</li>
                        @endforeach
                    </ul>
                </article>

                {{-- Converter & sound editor --}}
                <article class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8 lg:col-span-3">
                    <span class="grid size-11 place-items-center rounded-2xl bg-accent-50 text-accent-600 ring-1 ring-accent-100"><x-lucide-audio-waveform class="size-5" /></span>
                    <h3 class="mt-5 text-xl font-extrabold tracking-tight text-ink-900">Smaller videos, your own sounds</h3>
                    <p class="mt-2 leading-7 text-ink-600">Shrink a recording to the size you need, or change its format, right in your browser. Record and edit sounds with effects, then play them in your meetings and videos.</p>
                    <ul class="mt-5 space-y-2.5 text-sm font-medium text-ink-700">
                        @foreach ([['shrink', 'Video converter, to the size you pick'], ['mic', 'Sound editor with recording'], ['lock', 'Your files stay on your computer']] as [$icon, $label])
                            <li class="flex items-center gap-2.5"><x-dynamic-component :component="'lucide-' . $icon" class="size-4 text-brand-600" /> {{ $label }}</li>
                        @endforeach
                    </ul>
                </article>
            </div>

            <div class="mt-10 text-center">
                <a href="{{ route('features') }}" class="btn btn-lg btn-light">Explore all features <x-lucide-arrow-right class="size-5" /></a>
            </div>
        </div>
    </section>

    {{-- See it work: short screen videos (shown once at least two of them exist) --}}
    @php
        $showReel = collect([
            ['studio', 'Live Studio', 'Scenes, lower thirds and effects, live in the meeting', 'studio'],
            ['golive', 'Go live', 'Facebook, YouTube and TikTok, with comments on screen', 'streaming'],
            ['products', 'Sell on screen', 'A product with a Buy now button while you talk', 'products'],
            ['editor', 'Video editor', 'Cut, add titles and save, right in your browser', 'editor'],
        ])->filter(fn (array $clip) => is_file(public_path('videos/features/' . $clip[0] . '.mp4')));
    @endphp
    @if ($showReel->count() >= 2)
        <section class="py-20 sm:py-28" aria-labelledby="reel-title">
            <div class="container-page">
                <x-marketing.section-heading eyebrow="See it work" id="reel-title"
                    title="Watch LemonJuice <span class='text-zest'>do the work</span>"
                    lead="Short clips of the real app: the studio, going live, selling on screen and the video editor. No sound needed." />
                <div class="reveal-group mt-12 grid grid-cols-1 gap-6 md:grid-cols-2">
                    @foreach ($showReel as [$video, $title, $text, $anchor])
                        <div class="rounded-[1.75rem] bg-white p-3 shadow-soft ring-1 ring-ink-100">
                            <x-marketing.feature-video :name="$video" :label="$title" class="!rounded-2xl !shadow-none" />
                            <a href="{{ route('features') }}#{{ $anchor }}" class="group flex items-center justify-between gap-4 rounded-2xl px-3 pt-4 pb-2">
                                <span><span class="block font-extrabold text-ink-900">{{ $title }}</span><span class="mt-0.5 block text-sm text-ink-600">{{ $text }}</span></span>
                                <x-lucide-arrow-up-right class="size-5 shrink-0 text-ink-400 transition group-hover:text-ink-900" />
                            </a>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    {{-- Webinars --}}
    <section id="webinars" class="relative isolate overflow-hidden bg-ink-950 py-20 text-white sm:py-28" aria-labelledby="webinars-title">
        <div aria-hidden="true" class="absolute -top-32 -left-24 -z-10 size-[30rem] rounded-full bg-lemon-400/20 blur-3xl"></div>
        <div aria-hidden="true" class="absolute -right-24 -bottom-40 -z-10 size-[26rem] rounded-full bg-lemon-400/15 blur-3xl"></div>
        <div class="container-page grid grid-cols-1 gap-12 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] lg:items-center">
            <div>
                <x-marketing.section-heading dark align="left" eyebrow="Webinars" id="webinars-title"
                    title="Webinars without the monthly add-on"
                    lead="Speakers on stage, everyone else in the audience with chat, reactions and a raised hand. Up to {{ $webinar['maxPeople'] }} people for {{ $offer }}, on any plan. You only pay for the webinars you run." />
                <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                    <a href="{{ route('pricing') }}#webinar-time" class="btn btn-lg btn-white">Work out the cost <x-lucide-arrow-right class="size-5" /></a>
                    <a href="{{ route('features') }}#webinars" class="btn btn-lg btn-ghost text-white! hover:bg-white/10!">How webinars work</a>
                </div>
            </div>
            <ul class="reveal-group grid grid-cols-1 gap-4 sm:grid-cols-2">
                @foreach ([
                    ['coins', 'One price, any audience', $offer . ', the same for 20 people or ' . $webinar['maxPeople'] . '. Nothing to pay in months without a webinar.'],
                    ['hourglass', 'What you don’t use stays', 'A 90-minute webinar leaves the rest of your time for the next one. Practising before you go on air is free.'],
                    ['hand', 'Raise hands, join the stage', 'See who wants to speak and let them up with one click, or let the line move by itself. Up to ' . WebinarStage::SEATS . ' people talk at a time.'],
                    ['message-square', 'An audience that talks back', 'The audience watches a few seconds behind, with chat and reactions, and no microphones getting in the way.'],
                ] as [$icon, $title, $text])
                    <li class="rounded-3xl bg-white/5 p-6 ring-1 ring-white/10">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-6 text-lemon-300" />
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
            <ol class="reveal-group relative mt-14 grid grid-cols-1 gap-6 md:grid-cols-3">
                <div aria-hidden="true" class="absolute top-8 right-[16%] left-[16%] hidden h-px bg-gradient-to-r from-lemon-200 via-lemon-500 to-lemon-200 md:block"></div>
                @foreach ([
                    ['user-plus', 'Create your free account', 'Sign up with your e-mail. No card, nothing to download.'],
                    ['send', 'Start a meeting, share the link', 'Start now or schedule for later. Guests join from the link on any device.'],
                    ['clapperboard', 'Go live and record', 'Turn on the studio, pick a scene and hit record. The video is saved on your computer.'],
                ] as $i => [$icon, $title, $text])
                    <li class="relative rounded-3xl bg-white p-7 text-center shadow-soft ring-1 ring-ink-100">
                        <span class="relative mx-auto grid size-16 place-items-center rounded-2xl bg-gradient-to-br from-lemon-300 to-lemon-500 text-ink-950 shadow-glow">
                            <x-dynamic-component :component="'lucide-' . $icon" class="size-7" />
                            <span class="absolute -top-2 -right-2 grid size-7 place-items-center rounded-full bg-accent-500 text-xs font-extrabold text-ink-950 ring-4 ring-(--lj-surface)">{{ $i + 1 }}</span>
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
                    title="Why pay more for less?"
                    lead="Zoom and Meet make you a meeting, then send you to pricier plans, add-ons and separate apps for the rest. LemonJuice creates everything in one plan{{ Currency::usd() ? '' : ', priced in pesos' }}." />
                <a href="{{ route('compare') }}" class="btn btn-lg btn-white mt-8">See the full comparison <x-lucide-arrow-right class="size-5" /></a>
            </div>
            <div>
                <p class="mb-3 text-xs font-semibold text-ink-300 md:hidden">Swipe the table sideways to see Zoom and Google Meet <x-lucide-arrow-right class="inline size-3.5" /></p>
                <div class="relative overflow-x-auto rounded-3xl bg-white/5 ring-1 ring-white/10">
                    <table class="w-full min-w-[34rem] text-left text-sm">
                        <caption class="sr-only">LemonJuice compared with Zoom and Google Meet</caption>
                        <thead>
                            <tr class="border-b border-white/10 text-xs tracking-wide text-ink-300 uppercase">
                                <th scope="col" class="sticky left-0 z-10 bg-[color-mix(in_oklab,var(--color-ink-950),white_5%)] px-4 py-4 font-bold sm:px-5"><span class="sr-only">Feature</span></th>
                                <th scope="col" class="bg-lemon-400/15 px-5 py-4 font-extrabold text-white">LemonJuice</th>
                                <th scope="col" class="px-5 py-4 font-bold">Zoom</th>
                                <th scope="col" class="px-5 py-4 font-bold">Google Meet</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-white/10 text-ink-200">
                            <tr>
                                <th scope="row" class="sticky left-0 z-10 w-28 bg-[color-mix(in_oklab,var(--color-ink-950),white_5%)] px-4 py-4 font-semibold text-white shadow-[1px_0_0_rgb(255_255_255/0.1)] sm:w-auto sm:px-5">Free plan</th>
                                <td class="bg-lemon-400/10 px-5 py-4">{{ Plans::peopleLabel($free['maxParticipants']) }}, {{ lcfirst(Plans::monthlyLabel($free['monthlyMinutes'])) }}, {{ lcfirst(Plans::meetingLengthLabel($free['maxMeetingMinutes'])) }} on a meeting</td>
                                <td class="px-5 py-4">100 people, 40 min</td>
                                <td class="px-5 py-4">100 people, 60 min (3+ people)</td>
                            </tr>
                            <tr>
                                <th scope="row" class="sticky left-0 z-10 w-28 bg-[color-mix(in_oklab,var(--color-ink-950),white_5%)] px-4 py-4 font-semibold text-white shadow-[1px_0_0_rgb(255_255_255/0.1)] sm:w-auto sm:px-5">Entry paid plan</th>
                                <td class="bg-lemon-400/10 px-5 py-4"><span class="font-bold text-white">{{ Currency::price($starter) }}/month</span>, {{ $starter['maxParticipants'] }} people</td>
                                <td class="px-5 py-4">US$16.99/user/month, 100 people</td>
                                <td class="px-5 py-4">US$7/user/month (1-year plan), 100 people</td>
                            </tr>
                            <tr>
                                <th scope="row" class="sticky left-0 z-10 w-28 bg-[color-mix(in_oklab,var(--color-ink-950),white_5%)] px-4 py-4 font-semibold text-white shadow-[1px_0_0_rgb(255_255_255/0.1)] sm:w-auto sm:px-5">Recording on the entry plan</th>
                                <td class="bg-lemon-400/10 px-5 py-4">Yes, saved on your computer</td>
                                <td class="px-5 py-4">Yes, 10 GB cloud</td>
                                <td class="px-5 py-4">No (Business Standard+)</td>
                            </tr>
                            <tr>
                                <th scope="row" class="sticky left-0 z-10 w-28 bg-[color-mix(in_oklab,var(--color-ink-950),white_5%)] px-4 py-4 font-semibold text-white shadow-[1px_0_0_rgb(255_255_255/0.1)] sm:w-auto sm:px-5">Studio effects in the call</th>
                                <td class="bg-lemon-400/10 px-5 py-4">Scenes, layers, overlays, audio mixer</td>
                                <td class="px-5 py-4">Backgrounds, filters, Immersive View</td>
                                <td class="px-5 py-4">Backgrounds, blur, filters</td>
                            </tr>
                            <tr>
                                <th scope="row" class="sticky left-0 z-10 w-28 bg-[color-mix(in_oklab,var(--color-ink-950),white_5%)] px-4 py-4 font-semibold text-white shadow-[1px_0_0_rgb(255_255_255/0.1)] sm:w-auto sm:px-5">Go live with comments on screen</th>
                                <td class="bg-lemon-400/10 px-5 py-4">Yes, on {{ $starter['name'] }}</td>
                                <td class="px-5 py-4">Streams on Pro; comments on screen not documented</td>
                                <td class="px-5 py-4">YouTube only, Enterprise editions</td>
                            </tr>
                            <tr>
                                <th scope="row" class="sticky left-0 z-10 w-28 bg-[color-mix(in_oklab,var(--color-ink-950),white_5%)] px-4 py-4 font-semibold text-white shadow-[1px_0_0_rgb(255_255_255/0.1)] sm:w-auto sm:px-5">Sell on screen</th>
                                <td class="bg-lemon-400/10 px-5 py-4">Yes, on {{ $starter['name'] }}</td>
                                <td class="px-5 py-4">Webinars Plus only, from US$99/month</td>
                                <td class="px-5 py-4">No</td>
                            </tr>
                            <tr>
                                <th scope="row" class="sticky left-0 z-10 w-28 bg-[color-mix(in_oklab,var(--color-ink-950),white_5%)] px-4 py-4 font-semibold text-white shadow-[1px_0_0_rgb(255_255_255/0.1)] sm:w-auto sm:px-5">Video editor</th>
                                <td class="bg-lemon-400/10 px-5 py-4">Yes, every plan, with AI clips on {{ $starter['name'] }}</td>
                                <td class="px-5 py-4">Trim only</td>
                                <td class="px-5 py-4">Separate app (Google Vids)</td>
                            </tr>
                            <tr>
                                <th scope="row" class="sticky left-0 z-10 w-28 bg-[color-mix(in_oklab,var(--color-ink-950),white_5%)] px-4 py-4 font-semibold text-white shadow-[1px_0_0_rgb(255_255_255/0.1)] sm:w-auto sm:px-5">Webinars</th>
                                <td class="bg-lemon-400/10 px-5 py-4">On any plan: {{ $offer }}, up to {{ $webinar['maxPeople'] }} people</td>
                                <td class="px-5 py-4">Separate plan, from US$89/month</td>
                                <td class="px-5 py-4">Live streaming on Enterprise editions</td>
                            </tr>
                        </tbody>
                    </table>
                    <p class="border-t border-white/10 px-5 py-3 text-xs text-ink-400">Competitor facts and list prices as checked on their own sites on 28 December 2026 (US$, per user); they may change. Sources on our <a href="{{ route('compare') }}#sources" class="underline hover:text-white">compare page</a>.</p>
                </div>
            </div>
        </div>
    </section>

    {{-- Pricing teaser --}}
    <section class="py-20 sm:py-28" aria-labelledby="pricing-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Pricing" id="pricing-title"
                title="Simple prices, in {{ Currency::words() }}"
                lead="Start free, with the studio, recording and webinars. Get {{ $starter['name'] }} when you meet with more than one person or want to go live. Pay for a month or a year. No auto-renewal, no surprises." />
            <x-marketing.plan-cards :plans="$plans" compact class="mt-14" />
            <div class="mx-auto mt-6 flex max-w-4xl flex-col items-start gap-4 rounded-3xl bg-ink-950 p-6 text-white shadow-lift sm:flex-row sm:items-center sm:justify-between sm:p-7">
                <div class="flex items-start gap-4">
                    <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-lemon-400 text-ink-950"><x-lucide-presentation class="size-5" /></span>
                    <div>
                        <p class="font-extrabold">More than {{ $starter['maxParticipants'] }} people? Run a webinar.</p>
                        <p class="mt-1 text-sm leading-6 text-ink-300">{{ $offer }}, for up to {{ $webinar['maxPeople'] }} people, on any plan. What you don't use stays for next time.</p>
                    </div>
                </div>
                <a href="{{ route('pricing') }}#webinar-time" class="btn btn-white shrink-0">Work out the cost <x-lucide-arrow-right class="size-4" /></a>
            </div>
        </div>
    </section>

    {{-- Use cases --}}
    <section class="bg-ink-50/70 py-20 sm:py-28" aria-labelledby="uses-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Use cases" id="uses-title"
                title="Made for the way Filipinos meet"
                lead="Stand-ups, online classes, coaching calls, podcasts, prayer meetings and live selling: one link, and everything that comes after." />
            <div class="reveal-group mt-14 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ([
                    ['teams', 'Teams & remote work', 'Daily stand-ups, client calls and all-hands, recorded when it matters.', 'team-video-conference', 'A team in a modern office on a video call with a remote colleague'],
                    ['classes', 'Online classes & tutoring', 'Teach live, share your screen and record the lesson for students who missed it.', 'online-class-student', 'A student taking notes during an online class with her teacher'],
                    ['coaches', 'Coaches & consultants', 'Run sessions that look professional, with your name and logo on the stage.', 'coach-video-call-sofa', 'A coach talking to a group of clients on a laptop video call'],
                    ['podcasts', 'Podcasts & live shows', 'Record remote guests with lower thirds and music, straight to an MP4 on your computer.', 'podcast-two-hosts', 'Two podcast hosts talking into studio microphones'],
                    ['communities', 'Churches & communities', 'Prayer meetings, Bible studies, choir practice and org meetings, with occasion packs for the season.', 'musician-recording-session', 'A woman playing guitar while recording a session with a camera'],
                    ['sellers', 'Online sellers', 'Show products face to face, answer buyers live and put your promos on a banner.', 'online-seller-team', 'Two online sellers checking an order beside their laptop'],
                ] as [$anchor, $title, $text, $img, $alt])
                    <a href="{{ route('use-cases') }}#{{ $anchor }}" class="group overflow-hidden rounded-3xl bg-white shadow-soft ring-1 ring-ink-100 transition hover:-translate-y-0.5 hover:shadow-lift">
                        <div class="aspect-[16/10] overflow-hidden">
                            <x-marketing.photo :src="'images/marketing/' . $img . '.webp'" :alt="$alt" sizes="(min-width: 1024px) 400px, (min-width: 640px) 50vw, 100vw" class="size-full transition duration-500 group-hover:scale-[1.03]" />
                        </div>
                        <div class="p-6">
                            <h3 class="flex items-center justify-between gap-3 text-lg font-extrabold text-ink-900">{{ $title }} <x-lucide-arrow-up-right class="size-5 shrink-0 text-ink-300 transition group-hover:text-brand-600" aria-hidden="true" /></h3>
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
