<x-layouts.marketing
    title="Live Studio: Replace OBS in Your Browser · Meetly"
    description="Scenes with cut and fade, freely placed sources, layers, an audio mixer and a branding kit in every meeting. Recorded as you see it. No OBS to install."
    :canonical="route('studio')"
    :schema="$schema">

    <x-marketing.page-hero crumb="Live Studio" eyebrow="Live Studio"
        title="Your meeting is <span class='text-gradient'>the studio</span>"
        lead="Scenes, sources, layers and an audio mixer, live inside every Meetly meeting. Everything OBS did for your calls, with nothing to install. Record it exactly as everyone sees it, then polish it in the built-in editor.">
        <a href="{{ route('register') }}" class="btn btn-lg btn-primary">Try it free <x-lucide-arrow-right class="size-5" /></a>
        <a href="#replace-obs" class="btn btn-lg btn-light">Why you can drop OBS</a>
        <x-slot:below>
            <div class="mx-auto mt-14 max-w-6xl">
                <x-marketing.studio-mockup priority />
            </div>
        </x-slot:below>
    </x-marketing.page-hero>

    {{-- Replace OBS --}}
    <section id="replace-obs" class="py-16 sm:py-24" aria-labelledby="obs-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Replace OBS" id="obs-title"
                title="Everything you used OBS for, inside the meeting"
                lead="No streaming software, no virtual camera, no audio routing apps. Build your scenes in Meetly and the whole room sees them, live." />

            <div class="mt-14 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['clapperboard', 'Scenes', 'Make an intro, a talk, an interview and a break scene. Switch with a cut or a smooth fade, or use keys 1 to 9.'],
                    ['move', 'Sources anywhere', 'Drop in cameras, screen shares, images, video clips, text and colour blocks. Drag and resize them wherever you like.'],
                    ['layers', 'Layers', 'Put your logo on top and the background at the back. Lock, hide, crop or fade any layer.'],
                    ['sliders-horizontal', 'Audio mixer', 'A fader, mute button and live meter for your mic, each guest, music, clips and sound effects.'],
                    ['mic', 'Extra cameras & mics', 'Add a second camera or another microphone from the same computer and mix it into the show.'],
                    ['palette', 'Branding kit', 'Your logo as a corner bug and your brand colours on text and lower thirds, one click away.'],
                    ['layout-template', 'Scene templates', 'Save a set of scenes once and reuse it in every room, every week.'],
                    ['circle-dot', 'Recorded as you see it', 'The recording is the same stage and the same mix your audience saw. No second app, no export step.'],
                ] as [$icon, $title, $text])
                    <article class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
                        <span class="grid size-11 place-items-center rounded-2xl bg-brand-600 text-white shadow-glow"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
                        <h3 class="mt-4 font-extrabold text-ink-900">{{ $title }}</h3>
                        <p class="mt-1.5 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </article>
                @endforeach
            </div>

            <div class="mt-8 grid grid-cols-1 gap-5 lg:grid-cols-2">
                <div class="rounded-3xl bg-ink-50 p-6 ring-1 ring-ink-100 sm:p-8">
                    <h3 class="text-lg font-extrabold text-ink-900">The old way</h3>
                    <ol class="mt-4 space-y-3 text-sm leading-6 text-ink-600">
                        @foreach (['Install OBS and learn it', 'Set up a virtual camera for the meeting app', 'Route your music and mics with extra software', 'Record in yet another place, then fix the sound'] as $step)
                            <li class="flex gap-3"><x-lucide-x class="mt-0.5 size-4 shrink-0 text-ink-400" /> {{ $step }}</li>
                        @endforeach
                    </ol>
                </div>
                <div class="rounded-3xl bg-ink-950 p-6 text-white shadow-lift sm:p-8">
                    <h3 class="text-lg font-extrabold">With Meetly</h3>
                    <ol class="mt-4 space-y-3 text-sm leading-6 text-ink-300">
                        @foreach (['Open your meeting in the browser', 'Pick a scene template or build your own', 'Set your levels in the mixer', 'Press record. What they see is what you get'] as $step)
                            <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-400" /> {{ $step }}</li>
                        @endforeach
                    </ol>
                </div>
            </div>
        </div>
    </section>

    {{-- Effects --}}
    <section class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="effects-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Real-time effects" id="effects-title"
                title="Effects that make it feel like a show"
                lead="The host runs the studio from a panel next to the meeting. Everyone sees the same stage at the same moment, on phones and computers alike." />

            <div class="mt-14 grid grid-cols-1 gap-5 md:grid-cols-2 lg:grid-cols-3">
                @foreach ([
                    ['layout-grid', 'Layouts', 'Auto, grid, speaker, side by side, screen share, picture-in-picture or solo. Switch with one tap, and spotlight or hide anyone.', 'brand'],
                    ['image', 'Backgrounds & blur', 'Blur a messy room or put yourself in front of a clean background, right in the browser.', 'brand'],
                    ['frame', 'Frames & themes', 'Animated frames around the stage, your logo in the corner and lower thirds in your brand colours.', 'brand'],
                    ['type', 'Lower thirds', 'Show each speaker\'s name and title, the way TV does. Set them once, show them on cue.', 'accent'],
                    ['megaphone', 'Banners & cards', 'A headline bar or scrolling ticker, a pinned chat message, and full-screen cards like "Starting soon", "Be right back" and "Thanks for watching".', 'accent'],
                    ['timer', 'Hot-seat timer', 'A countdown on the stage for quizzes, pitches, open-mic turns and Q&A. Everyone sees the same seconds.', 'accent'],
                    ['volume-2', 'Soundboard', 'Applause, cheer, drumroll, ta-da, gong, air horn, sad trombone and more, played for the whole room.', 'emerald'],
                    ['music', 'Music', 'Background music for your intro, your breaks and your outro, mixed into the meeting and the recording.', 'emerald'],
                    ['sparkles', 'Falling effects', 'Confetti, hearts, snow and sparkles for birthdays, wins and big announcements.', 'emerald'],
                ] as [$icon, $title, $text, $tone])
                    @php
                        $toneClass = ['brand' => 'bg-brand-50 text-brand-700 ring-brand-100', 'accent' => 'bg-accent-50 text-accent-600 ring-accent-100', 'emerald' => 'bg-emerald-50 text-emerald-700 ring-emerald-100'][$tone];
                    @endphp
                    <article class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100 sm:p-7">
                        <span class="grid size-12 place-items-center rounded-2xl ring-1 {{ $toneClass }}"><x-dynamic-component :component="'lucide-' . $icon" class="size-6" /></span>
                        <h3 class="mt-5 text-lg font-extrabold text-ink-900">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </article>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Occasion packs --}}
    <section class="py-4 sm:py-8" aria-labelledby="occasions-title">
        <div class="container-page">
            <div class="relative isolate overflow-hidden rounded-[2rem] bg-gradient-to-br from-accent-500 via-accent-600 to-brand-700 px-6 py-12 text-white shadow-lift sm:px-12 sm:py-16">
                <div aria-hidden="true" class="absolute inset-0 -z-10 bg-[radial-gradient(rgb(255_255_255/0.18)_1.5px,transparent_1.5px)] bg-[size:26px_26px] opacity-60"></div>
                <div class="grid grid-cols-1 gap-10 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] lg:items-center">
                    <div>
                        <p class="inline-flex items-center gap-2 rounded-full bg-white/15 px-3 py-1 text-xs font-bold tracking-wide uppercase ring-1 ring-white/25"><x-lucide-party-popper class="size-3.5" /> Philippine occasion packs</p>
                        <h2 id="occasions-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance sm:text-4xl">Made for our calendar</h2>
                        <p class="mt-4 text-lg leading-8 text-white/85">Ready-made decor for the dates Filipinos actually celebrate. Turn one on and the whole stage dresses up for the season: frames, falling effects and greetings, in one tap.</p>
                    </div>
                    <ul class="flex flex-wrap gap-2.5">
                        @foreach (['Ber months', 'Simbang Gabi', 'Noche Buena', 'Pasko', 'New Year', 'Three Kings', 'Chinese New Year', 'Black Nazarene', 'Holy Week', 'Easter Sunday', 'Araw ng Kagitingan', 'Labor Day', 'Independence Day', 'National Heroes Day', 'Undas', 'Bonifacio Day', 'Ramadan & Eid'] as $occasion)
                            <li class="rounded-full bg-white/15 px-3.5 py-2 text-sm font-semibold ring-1 ring-white/25 backdrop-blur">{{ $occasion }}</li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </div>
    </section>

    {{-- Recording --}}
    <section id="record" class="py-16 sm:py-24" aria-labelledby="record-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div class="relative">
                <div class="overflow-hidden rounded-3xl shadow-lift ring-1 ring-ink-100">
                    <x-marketing.photo src="images/marketing/creator-ring-light.webp" alt="A creator recording a show at home with a ring light" class="aspect-[4/3] w-full" />
                </div>
                <div class="absolute right-3 -bottom-6 w-64 rounded-2xl bg-white p-4 shadow-lift ring-1 ring-ink-100 sm:-right-6">
                    <p class="flex items-center gap-2 text-xs font-bold tracking-wide text-ink-500 uppercase"><x-lucide-circle-dot class="size-4 text-accent-500" /> Recording</p>
                    <div class="mt-3 space-y-2 text-sm">
                        <p class="flex items-center justify-between"><span class="text-ink-600">Saved on this device</span><x-lucide-circle-check class="size-4 text-emerald-600" /></p>
                        <p class="flex items-center justify-between"><span class="text-ink-600">Uploading to library</span><span class="font-mono text-xs font-bold text-brand-700">68%</span></p>
                        <div class="h-1.5 rounded-full bg-ink-100"><div class="h-1.5 w-2/3 rounded-full bg-brand-500"></div></div>
                    </div>
                </div>
            </div>
            <div>
                <p class="eyebrow"><x-lucide-circle-dot class="size-3.5" /> Record the show</p>
                <h2 id="record-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance text-ink-900 sm:text-4xl">What everyone sees is what gets recorded</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">The recording is the host's stage: the layout, lower thirds, frames and effects, with every voice, the music, the soundboard and any shared-tab audio mixed in. No editing needed to make it look good.</p>
                <ol class="mt-8 space-y-5">
                    @foreach ([
                        ['Press record', 'Recording happens in your browser and is written to your device as it goes, so a crash or a closed tab loses only seconds.'],
                        ['Stop and save', 'The video is packed into a regular MP4 and uploaded to your Meetly library.'],
                        ['Get the transcript and clips', 'Meetly transcribes it, and on Starter and up AI suggests short clips for reels.'],
                    ] as $i => [$title, $text])
                        <li class="flex gap-4">
                            <span class="grid size-9 shrink-0 place-items-center rounded-full bg-brand-600 text-sm font-extrabold text-white">{{ $i + 1 }}</span>
                            <span><span class="block font-bold text-ink-900">{{ $title }}</span><span class="mt-1 block text-sm leading-6 text-ink-600">{{ $text }}</span></span>
                        </li>
                    @endforeach
                </ol>
            </div>
        </div>
    </section>

    {{-- Editor --}}
    <section class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="editor-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Built-in editor" id="editor-title"
                title="Then fix it, right where it lives"
                lead="Open any recording in the editor. Split, move, trim and cut. Blur faces or screens. Mute the parts nobody should hear. Save an edited copy and keep the original." />
            <div class="mx-auto mt-14 max-w-5xl">
                <x-marketing.editor-mockup />
            </div>
            <div class="mx-auto mt-10 grid max-w-5xl grid-cols-2 gap-4 md:grid-cols-4">
                @foreach ([['split', 'Split & move'], ['scissors', 'Trim & cut'], ['scan-face', 'Blur faces & screens'], ['volume-x', 'Mute parts']] as [$icon, $label])
                    <div class="flex items-center gap-3 rounded-2xl bg-white p-4 text-sm font-bold text-ink-800 shadow-soft ring-1 ring-ink-100">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-5 shrink-0 text-brand-600" /> {{ $label }}
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Made for --}}
    <section class="py-16 sm:py-24" aria-labelledby="for-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Made for" id="for-title" title="Shows, classes, services and celebrations" />
            <div class="mt-14 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['podcast-two-hosts', 'Podcasts', 'Remote guests, lower thirds and music, recorded in one go.', 'Two podcast hosts talking into microphones', 'podcasts'],
                    ['online-class-student', 'Classes', 'Timers for quizzes, cards for breaks, replays for absentees.', 'A student in an online class with her teacher on screen', 'classes'],
                    ['musician-recording-session', 'Churches & communities', 'Worship, prayer meetings and choir practice with seasonal packs.', 'A musician recording a session with a camera', 'communities'],
                    ['creator-ring-light', 'Creators & sellers', 'Live product demos and Q&A, then clips for your page.', 'A creator talking to the camera with a ring light', 'sellers'],
                ] as [$img, $title, $text, $alt, $anchor])
                    <a href="{{ route('use-cases') }}#{{ $anchor }}" class="group overflow-hidden rounded-3xl bg-white shadow-soft ring-1 ring-ink-100 transition hover:-translate-y-0.5 hover:shadow-lift">
                        <div class="aspect-[4/3] overflow-hidden">
                            <x-marketing.photo :src="'images/marketing/' . $img . '.webp'" :alt="$alt" sizes="(min-width: 1024px) 300px, (min-width: 640px) 50vw, 100vw" class="size-full transition duration-500 group-hover:scale-[1.03]" />
                        </div>
                        <div class="p-5">
                            <h3 class="font-extrabold text-ink-900">{{ $title }}</h3>
                            <p class="mt-1.5 text-sm leading-6 text-ink-600">{{ $text }}</p>
                        </div>
                    </a>
                @endforeach
            </div>
        </div>
    </section>

    <x-marketing.faq :items="$faqs" class="bg-ink-50/70" title="Live Studio questions" />

    <x-marketing.cta title="Run your next meeting like a show." />
</x-layouts.marketing>
