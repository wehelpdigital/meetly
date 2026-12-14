@use('App\Support\Plans')
@php
    $standardMax = (int) config('plans.standard_room_max', 10);
    $largest = (int) $pricing['maxPeople'];
    $freeSize = (int) $pricing['freePeople'];
    $starter = $plans['starter'];
    $lowestCredit = \App\Support\Plans::money(min(array_column(\App\Support\Credits::tierTable(), 'price')));
    $clipPlans = collect($plans)->filter(fn ($p) => $p['aiClips'])->pluck('name')->all();
@endphp
<x-layouts.marketing
    title="Features: Meetings, Webinars, Studio & AI · Meetly"
    description="Video meetings and webinars, a studio that replaces OBS, recording, AI transcripts, a whiteboard, join forms and booking pages, all in your browser."
    :canonical="route('features')"
    :schema="$schema">

    <x-marketing.page-hero crumb="Features" eyebrow="Features"
        title="Meet, record, edit and share <span class='text-gradient'>in one place</span>"
        lead="Meetly covers the whole journey of a meeting: the live call, the studio effects, the recording, the edit and the highlights you send out after.">
        <a href="{{ route('register') }}" class="btn btn-lg btn-primary">Start free <x-lucide-arrow-right class="size-5" /></a>
        <a href="{{ route('studio') }}" class="btn btn-lg btn-light"><x-lucide-wand-sparkles class="size-5 text-brand-600" /> See the Live Studio</a>
        <x-slot:below>
            <nav aria-label="On this page" class="mx-auto mt-12 flex max-w-4xl flex-wrap justify-center gap-2">
                @foreach (['meetings' => 'HD meetings', 'collab' => 'Whiteboard & files', 'webinars' => 'Webinars', 'studio' => 'Live Studio', 'recording' => 'Recording', 'editor' => 'Editor', 'ai' => 'AI transcripts & clips', 'share' => 'Share pages', 'branding' => 'Your brand', 'registration' => 'Join forms & attendance', 'bookings' => 'Booking pages', 'devices' => 'Any device', 'payments' => 'GCash & PayPal'] as $id => $label)
                    <a href="#{{ $id }}" class="rounded-full bg-white px-4 py-2 text-sm font-semibold text-ink-700 shadow-soft ring-1 ring-ink-100 hover:text-brand-700 hover:ring-brand-200">{{ $label }}</a>
                @endforeach
            </nav>
        </x-slot:below>
    </x-marketing.page-hero>

    {{-- HD meetings --}}
    <section id="meetings" class="py-16 sm:py-24" aria-labelledby="meetings-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div class="relative">
                <div class="overflow-hidden rounded-3xl shadow-lift ring-1 ring-ink-100">
                    <x-marketing.photo src="images/marketing/hybrid-office-meeting.webp" alt="Coworkers around a conference table on a video call with a remote colleague on the wall screen" class="aspect-[4/3] w-full" />
                </div>
                <div class="absolute -bottom-6 left-4 flex items-center gap-3 rounded-2xl bg-white p-3 pr-5 shadow-lift ring-1 ring-ink-100 sm:left-8">
                    <span class="grid size-10 place-items-center rounded-xl bg-emerald-50 text-emerald-600"><x-lucide-door-open class="size-5" /></span>
                    <span><span class="block text-sm font-bold text-ink-900">Ana is in the lobby</span><span class="block text-xs text-ink-500">Let her in when you're ready</span></span>
                </div>
            </div>
            <div>
                <p class="eyebrow"><x-lucide-video class="size-3.5" /> HD meetings</p>
                <h2 id="meetings-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance text-ink-900 sm:text-4xl">Video calls that just work, on any connection</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">Meetings of up to {{ $standardMax }} people connect browser to browser. With credits, rooms grow to {{ $largest }} people on our large-room servers, which adapt the video to each person's connection.</p>
                <ul class="mt-8 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    @foreach ([
                        ['party-popper', 'Fun filters & beauty', 'Smooth away spots and redness, or try on hats, cat ears and shades from 100 filters that follow your face.'],
                        ['message-square', 'Chat', 'Send links and notes, and pin a message on the stage.'],
                        ['smile', 'Reactions', 'Quick reactions float across the stage for everyone.'],
                        ['presentation', 'Present slides', 'Show PowerPoint, Keynote or Google Slides decks on the stage. Anyone can expand a shared screen or deck to fill their own screen.'],
                        ['door-open', 'Lobby', 'Guests wait until you let them in.'],
                        ['users', 'Up to ' . $largest . ' people', 'Rooms of more than ' . $freeSize . ' use credits on ' . $starter['name'] . '.'],
                    ] as [$icon, $title, $text])
                        <li class="flex gap-3">
                            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700 ring-1 ring-brand-100"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
                            <span><span class="block font-bold text-ink-900">{{ $title }}</span><span class="mt-0.5 block text-sm leading-6 text-ink-600">{{ $text }}</span></span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    {{-- Work together --}}
    <section id="collab" class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="collab-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Work together" id="collab-title"
                title="Draw, show and hand over files without leaving the call"
                lead="The things you reach for in every working session are built in, on every plan, Free included." />
            <ul class="mx-auto mt-12 grid max-w-5xl grid-cols-1 gap-5 md:grid-cols-3">
                @foreach ([
                    ['pen-line', 'Whiteboard', 'Open a shared board on the stage. Draw and highlight in colour, erase and undo, and save the board as a picture. Everyone sees each stroke as it happens, and you decide whether guests can draw.'],
                    ['monitor-up', 'Screen sharing', 'Share a tab with its sound, a window or your whole screen. Hosts choose whether guests may share too.'],
                    ['paperclip', 'File sharing', 'Send a PDF, a deck or a photo in the chat, up to 25 MB. Files are kept with the meeting, so you can download or delete them later.'],
                ] as [$icon, $title, $text])
                    <li class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100">
                        <span class="grid size-11 place-items-center rounded-2xl bg-brand-50 text-brand-700 ring-1 ring-brand-100"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
                        <h3 class="mt-4 font-extrabold text-ink-900">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </li>
                @endforeach
            </ul>
            <p class="mt-6 text-center text-sm text-ink-500">Shared files count toward your storage: {{ collect($plans)->map(fn ($p) => Plans::storageLabel($p['storageMb']) . ' on ' . $p['name'])->implode(', ') }}, and more with credits.</p>
        </div>
    </section>

    {{-- Webinars --}}
    <section id="webinars" class="py-16 sm:py-24" aria-labelledby="webinars-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div>
                <p class="eyebrow"><x-lucide-presentation class="size-3.5" /> Webinars</p>
                <h2 id="webinars-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance text-ink-900 sm:text-4xl">Webinars you only pay for when you run one</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">Turn any room into a webinar. Speakers are on stage; everyone else watches, chats and reacts. Up to {{ $freeSize }} people it is free on {{ $starter['name'] }}. Bigger webinars of up to {{ $largest }} people use credits, from {{ $lowestCredit }} per person per hour, with no monthly add-on.</p>
                <a href="{{ route('pricing') }}#credits" class="btn btn-primary mt-8">Work out the cost <x-lucide-arrow-right class="size-4" /></a>
            </div>
            <ul class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                @foreach ([
                    ['presentation', 'A stage for speakers', 'Hosts and invited speakers talk, show their camera and share their screen.'],
                    ['video-off', 'A calm audience', 'The audience joins without camera or microphone, so nobody talks over the speakers.'],
                    ['hand', 'Raise a hand', 'See who wants to speak, invite them to the stage, and send them back when they are done.'],
                    ['message-square', 'Chat & reactions', 'Questions and reactions from everyone, live on the stage if you like.'],
                ] as [$icon, $title, $text])
                    <li class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
                        <span class="grid size-10 place-items-center rounded-xl bg-brand-50 text-brand-700 ring-1 ring-brand-100"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
                        <h3 class="mt-4 font-bold text-ink-900">{{ $title }}</h3>
                        <p class="mt-1 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    {{-- Live Studio --}}
    <section id="studio" class="relative isolate overflow-hidden bg-ink-950 py-16 text-white sm:py-24" aria-labelledby="studio-title">
        <div aria-hidden="true" class="absolute -top-40 -right-20 -z-10 size-[32rem] rounded-full bg-brand-600/30 blur-3xl"></div>
        <div class="container-page">
            <div class="grid grid-cols-1 gap-10 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)] lg:items-end">
                <div>
                    <p class="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-bold tracking-wide text-brand-200 uppercase ring-1 ring-white/15"><x-lucide-wand-sparkles class="size-3.5" /> Live Studio</p>
                    <h2 id="studio-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance sm:text-4xl">A studio that replaces OBS</h2>
                </div>
                <p class="text-lg leading-8 text-ink-300">Scenes, sources, layers and an audio mixer, right inside the meeting. Everyone sees the same show, and the recording looks exactly like it. No OBS, no virtual camera, nothing to install. <a href="{{ route('studio') }}" class="font-bold text-white underline decoration-brand-400 underline-offset-4 hover:decoration-white">Tour the Live Studio</a></p>
            </div>
            <ul class="mt-12 grid grid-cols-2 gap-3 sm:gap-4 md:grid-cols-3 lg:grid-cols-5">
                @foreach ([
                    ['clapperboard', 'Scenes', 'Build scenes ahead, then switch with a cut or a fade'],
                    ['move', 'Sources anywhere', 'Place and resize cameras, screens, images, video and text'],
                    ['layers', 'Layers', 'Stack sources, lock them, fade them, hide them'],
                    ['sliders-horizontal', 'Audio mixer', 'A fader and level meter for every voice, clip and song'],
                    ['mic', 'Extra inputs', 'Add a second camera or microphone to your mix'],
                    ['palette', 'Branding kit', 'Your logo and brand colours, one click away'],
                    ['layout-template', 'Scene templates', 'Save a look once, reuse it in every room'],
                    ['type', 'Lower thirds & banners', 'Names, titles, headlines and tickers'],
                    ['image', 'Backgrounds & blur', 'Blur your room or swap it for a background'],
                    ['party-popper', 'Effects & sound', 'Soundboard, music, confetti, frames and Philippine occasion packs'],
                ] as [$icon, $title, $text])
                    <li class="rounded-2xl bg-white/5 p-4 ring-1 ring-white/10 sm:p-5">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-6 text-brand-300" />
                        <p class="mt-3 font-bold">{{ $title }}</p>
                        <p class="mt-1 text-sm leading-6 text-ink-400">{{ $text }}</p>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    {{-- Recording --}}
    <section id="recording" class="py-16 sm:py-24" aria-labelledby="recording-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div class="lg:order-2">
                <div class="relative overflow-hidden rounded-3xl shadow-lift ring-1 ring-ink-100">
                    <x-marketing.photo src="images/marketing/podcaster-home-studio.webp" alt="A host recording a show at home with a microphone, headphones and a laptop" class="aspect-[4/3] w-full" />
                    <span class="absolute top-4 left-4 flex items-center gap-2 rounded-full bg-accent-500 px-3 py-1 text-xs font-extrabold tracking-wider text-white shadow-lg"><span class="size-2 animate-pulse-dot rounded-full bg-white"></span> REC 24:10</span>
                </div>
            </div>
            <div class="lg:order-1">
                <p class="eyebrow"><x-lucide-circle-dot class="size-3.5" /> Recording</p>
                <h2 id="recording-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance text-ink-900 sm:text-4xl">Online meetings with recording, right in your browser</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">The host presses record and Meetly captures the stage exactly as everyone sees it, studio effects included, with every voice, the music and the sound effects mixed in.</p>
                <ul class="mt-6 space-y-3 text-ink-700">
                    <li class="flex gap-3"><x-lucide-shield-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> Saved to your device as it records: a crash or a closed tab costs seconds, not the meeting.</li>
                    <li class="flex gap-3"><x-lucide-cloud-upload class="mt-0.5 size-5 shrink-0 text-emerald-600" /> Uploaded to your Meetly library when you stop, ready to edit and share.</li>
                    <li class="flex gap-3"><x-lucide-hard-drive class="mt-0.5 size-5 shrink-0 text-emerald-600" /> Storage on every plan:
                        {{ collect($plans)->map(fn ($p) => $p['name'] . ' ' . Plans::storageLabel($p['storageMb']))->implode(', ') }}. Need more on {{ $starter['name'] }}? Add a storage pack with credits.</li>
                </ul>
            </div>
        </div>
    </section>

    {{-- Editor --}}
    <section id="editor" class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="editor-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)] lg:gap-16">
            <x-marketing.editor-mockup />
            <div>
                <p class="eyebrow"><x-lucide-scissors class="size-3.5" /> Built-in editor</p>
                <h2 id="editor-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance text-ink-900 sm:text-4xl">Edit the recording without leaving Meetly</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">No exporting to another app. Open a recording, fix it and save an edited copy. Your original stays untouched.</p>
                <dl class="mt-8 grid grid-cols-1 gap-5 sm:grid-cols-2">
                    @foreach ([
                        ['split', 'Split & move', 'Cut a recording into parts and put them in a new order.'],
                        ['crop', 'Trim & cut', 'Drop the waiting-for-everyone minutes and the off-topic bits.'],
                        ['scan-face', 'Blur', 'Hide a face, a screen or anything private.'],
                        ['volume-x', 'Mute parts', 'Silence a cough, a phone call or a slip of the tongue.'],
                    ] as [$icon, $title, $text])
                        <div>
                            <dt class="flex items-center gap-2 font-bold text-ink-900"><x-dynamic-component :component="'lucide-' . $icon" class="size-5 text-brand-600" /> {{ $title }}</dt>
                            <dd class="mt-1 text-sm leading-6 text-ink-600">{{ $text }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </div>
    </section>

    {{-- AI --}}
    <section id="ai" class="py-16 sm:py-24" aria-labelledby="ai-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div>
                <p class="eyebrow"><x-lucide-sparkles class="size-3.5" /> AI transcripts & clips</p>
                <h2 id="ai-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance text-ink-900 sm:text-4xl">Find what was said. Share the best moments.</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">Meetly transcribes your recordings so you can search them and jump to any line. Then AI picks the strongest moments and cuts them into short clips for Reels, TikTok or Shorts.</p>
                <div class="mt-8 overflow-hidden rounded-2xl ring-1 ring-ink-100">
                    <table class="w-full text-left text-sm">
                        <caption class="sr-only">AI minutes and clips per plan</caption>
                        <thead class="bg-ink-50 text-xs tracking-wide text-ink-500 uppercase">
                            <tr><th scope="col" class="px-4 py-3">Plan</th><th scope="col" class="px-4 py-3">Transcripts / month</th><th scope="col" class="px-4 py-3">AI clips</th></tr>
                        </thead>
                        <tbody class="divide-y divide-ink-100">
                            @foreach ($plans as $plan)
                                <tr>
                                    <th scope="row" class="px-4 py-3 font-bold text-ink-900">{{ $plan['name'] }}</th>
                                    <td class="px-4 py-3 text-ink-700">{{ number_format($plan['transcriptionMinutes']) }} min</td>
                                    <td class="px-4 py-3">@if ($plan['aiClips'])<x-lucide-check class="size-5 text-emerald-600" aria-label="Included" />@else<x-lucide-minus class="size-5 text-ink-300" aria-label="Not included" />@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="relative">
                <div class="rounded-3xl bg-white p-5 shadow-lift ring-1 ring-ink-100 sm:p-6">
                    <div class="flex items-center justify-between">
                        <p class="text-sm font-bold text-ink-900">Transcript · Q4 kick-off</p>
                        <span class="flex items-center gap-1.5 rounded-full bg-ink-50 px-3 py-1 text-xs text-ink-500 ring-1 ring-ink-100"><x-lucide-search class="size-3.5" /> "Cebu"</span>
                    </div>
                    <div class="mt-4 space-y-3 text-sm leading-6">
                        @foreach ([
                            ['03:58', 'Marco', 'Good morning, everyone. Let\'s start with the numbers.', false],
                            ['04:12', 'Marco', 'Sales grew in every region this quarter, so thank you all.', false],
                            ['06:40', 'Joy', 'Our customers in Cebu asked for exactly this feature!', true],
                            ['07:05', 'Grace', 'Then let\'s make it the first thing we ship in January.', false],
                        ] as [$t, $who, $line, $hit])
                            <p class="{{ $hit ? 'rounded-xl bg-brand-50 p-2 ring-1 ring-brand-100' : 'px-2' }}"><span class="font-mono text-xs text-ink-400">{{ $t }}</span> <span class="font-bold text-ink-900">{{ $who }}:</span> <span class="text-ink-600">{{ $line }}</span></p>
                        @endforeach
                    </div>
                </div>
                <div class="relative z-10 mx-4 -mt-4 grid grid-cols-3 gap-3 rounded-3xl bg-ink-950 p-4 shadow-lift sm:mx-8">
                    @foreach (['meet-filipina-smiling' => '0:38', 'meet-presenter' => '0:52', 'meet-teacher-smiling' => '0:41'] as $img => $len)
                        <div class="relative aspect-[9/14] overflow-hidden rounded-xl">
                            <x-marketing.photo :src="'images/marketing/' . $img . '.webp'" alt="An AI highlight clip in portrait format for reels" sizes="160px" class="absolute inset-0 size-full" />
                            <span class="absolute inset-x-0 bottom-0 flex items-center justify-between bg-gradient-to-t from-ink-950/90 to-transparent px-2 pt-5 pb-1.5 text-[10px] font-bold text-white"><x-lucide-play class="size-3 fill-current" /> {{ $len }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </section>

    {{-- Share pages --}}
    <section id="share" class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="share-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div class="lg:order-2">
                <p class="eyebrow"><x-lucide-share-2 class="size-3.5" /> Share pages</p>
                <h2 id="share-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance text-ink-900 sm:text-4xl">Send a link, not a 2 GB file</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">Every recording and clip can have its own clean page with a player. Paste the link in Messenger, Viber or e-mail, and people watch it right away. No downloads, no "file too large".</p>
                <ul class="mt-6 space-y-3 text-ink-700">
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> Share the full recording, an edited copy or a single clip</li>
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> Works on phones, so people watch where they already are</li>
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> You choose what to share; the rest of your library stays private</li>
                </ul>
            </div>
            <div class="lg:order-1">
                <div class="mx-auto max-w-lg overflow-hidden rounded-3xl bg-white shadow-lift ring-1 ring-ink-100">
                    <div class="flex items-center gap-2 border-b border-ink-100 px-4 py-3">
                        <x-brand.mark size="size-6" />
                        <span class="truncate text-xs font-medium text-ink-500">meetly.ph/s/kwentuhan-ep-12</span>
                    </div>
                    <div class="relative aspect-video">
                        <x-marketing.photo src="images/marketing/podcast-two-hosts.webp" alt="A shared podcast episode playing on a Meetly share page" sizes="(min-width: 1024px) 512px, 90vw" class="absolute inset-0 size-full" />
                        <span class="absolute inset-0 grid place-items-center bg-ink-950/20"><span class="grid size-14 place-items-center rounded-full bg-white/90 text-brand-700 shadow-lift"><x-lucide-play class="ml-0.5 size-6 fill-current" /></span></span>
                    </div>
                    <div class="p-5">
                        <p class="text-lg font-extrabold text-ink-900">Kwentuhan · Episode 12</p>
                        <p class="mt-1 text-sm text-ink-500">Recorded live with Meetly · 42 min</p>
                        <div class="mt-4 flex gap-2">
                            <span class="btn btn-primary btn-sm"><x-lucide-play class="size-3.5 fill-current" /> Watch</span>
                            <span class="btn btn-light btn-sm"><x-lucide-copy class="size-3.5" /> Copy link</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- Your brand --}}
    <section id="branding" class="py-16 sm:py-24" aria-labelledby="branding-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div>
                <p class="eyebrow"><x-lucide-palette class="size-3.5" /> Your brand · {{ $starter['name'] }}</p>
                <h2 id="branding-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance text-ink-900 sm:text-4xl">Your logo and colours, from the invite to the meeting</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">People who join your meetings and webinars see your business, not ours. Add your logo once, pick a colour theme or your own two colours, and Meetly uses them everywhere a guest looks.</p>
                <ul class="mt-6 space-y-3 text-ink-700">
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> The join screen, registration form and thank-you page</li>
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> Your booking pages and the e-mails guests get</li>
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> Eight ready colour themes, or your own; light, dark or full-colour pages</li>
                </ul>
            </div>
            <div class="mx-auto w-full max-w-md overflow-hidden rounded-3xl bg-white shadow-lift ring-1 ring-ink-100" aria-hidden="true">
                <div class="bg-gradient-to-br from-[#0F766E] to-[#0EA5E9] p-6 text-white">
                    <div class="flex items-center gap-3">
                        <span class="grid size-10 place-items-center rounded-xl bg-white/20 text-sm font-extrabold">BC</span>
                        <span><span class="block font-extrabold">Bayanihan Clinic</span><span class="block text-xs text-white/80">Online consultations</span></span>
                    </div>
                    <p class="mt-6 text-xl font-extrabold">Free health talk: caring for seniors</p>
                    <p class="mt-1 text-sm text-white/85">Sat, Jan 9 · 10:00 AM (Philippine time)</p>
                </div>
                <div class="space-y-3 p-6">
                    <div class="h-10 rounded-xl bg-ink-50 ring-1 ring-ink-200"></div>
                    <div class="h-10 rounded-xl bg-ink-50 ring-1 ring-ink-200"></div>
                    <span class="flex h-11 items-center justify-center rounded-xl bg-[#0F766E] text-sm font-bold text-white">Register</span>
                    <p class="text-center text-xs text-ink-400">Meetings by Meetly</p>
                </div>
            </div>
        </div>
    </section>

    {{-- Join forms, reminders, attendance, webhooks --}}
    <section id="registration" class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="registration-title">
        <div class="container-page">
            <x-marketing.section-heading :eyebrow="'Join forms & attendance · ' . $starter['name']" id="registration-title"
                title="Know who is coming, and who came"
                lead="Ask a few questions before people join a scheduled meeting or webinar, remind them before it starts, and take the list with you after." />
            <ul class="mx-auto mt-12 grid max-w-6xl grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ([
                    ['clipboard-list', 'Your own join form', 'Name and e-mail, an optional or required phone number, and up to 10 questions of your own: short answer, paragraph, dropdown or checkbox.'],
                    ['bell-ring', 'E-mail reminders', 'Remind registrants a week, a day, 3 hours, 1 hour or 15 minutes before a scheduled meeting, in their own time zone, with their personal join link. The confirmation adds it to their calendar.'],
                    ['external-link', 'Your thank-you link', 'Send people to your own page after they register, such as a welcome video, a payment page or a group chat.'],
                    ['users-round', 'Who joined', 'See everyone who registered and everyone who came in, with join and leave times for each session.'],
                    ['file-spreadsheet', 'Export to CSV', 'Download registrations, with every answer as a column, and attendance, ready for Excel or Google Sheets.'],
                    ['webhook', 'Webhooks', 'Send each registration and each person who joins to Zapier, Make, n8n or your own app, signed so you know it came from Meetly.'],
                ] as [$icon, $title, $text])
                    <li class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
                        <span class="grid size-10 place-items-center rounded-xl bg-brand-50 text-brand-700 ring-1 ring-brand-100"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
                        <h3 class="mt-4 font-bold text-ink-900">{{ $title }}</h3>
                        <p class="mt-1 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </li>
                @endforeach
            </ul>
            <p class="mt-6 text-center text-sm text-ink-500">Instant meetings skip the form and the reminders, so a quick call stays quick.</p>
        </div>
    </section>

    {{-- Booking pages --}}
    <section id="bookings" class="py-16 sm:py-24" aria-labelledby="bookings-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div class="lg:order-2">
                <p class="eyebrow"><x-lucide-calendar-check class="size-3.5" /> Booking pages · {{ $starter['name'] }}</p>
                <h2 id="bookings-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance text-ink-900 sm:text-4xl">Let people book you, in their time. See it in yours.</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">Share one link. Clients see your free times in their own time zone and pick one; Meetly creates the meeting and puts it on your list in Philippine time. No more "is that your 3 PM or mine?"</p>
                <ul class="mt-6 space-y-3 text-ink-700">
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> Your weekly hours, breaks between calls, notice time and how far ahead people can book</li>
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> No double bookings: taken times and your other meetings are skipped</li>
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> Your brand on the page, your questions on the form</li>
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> Confirmation and reminder e-mails for both of you, each in their own time</li>
                </ul>
            </div>
            <div class="lg:order-1">
                <div class="mx-auto max-w-md rounded-3xl bg-white p-6 shadow-lift ring-1 ring-ink-100" aria-hidden="true">
                    <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">30-minute discovery call</p>
                    <p class="mt-1 text-sm text-ink-600">Times in <strong class="text-ink-900">Sydney time</strong></p>
                    <div class="mt-5 grid grid-cols-3 gap-2 text-sm font-semibold">
                        @foreach (['11:00 AM', '11:30 AM', '1:00 PM', '1:30 PM', '2:00 PM', '3:30 PM'] as $i => $slot)
                            <span class="rounded-xl px-2 py-2.5 text-center ring-1 {{ $i === 2 ? 'bg-brand-600 text-white ring-brand-600' : 'bg-white text-ink-800 ring-ink-200' }}">{{ $slot }}</span>
                        @endforeach
                    </div>
                    <div class="mt-5 rounded-2xl bg-brand-50 p-4 text-sm ring-1 ring-brand-100">
                        <p class="font-bold text-ink-900">Tue 1:00 PM in Sydney</p>
                        <p class="mt-0.5 text-ink-600">That's 10:00 AM Philippine time for your host.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- Devices & payments --}}
    <section class="bg-ink-50/70 py-16 sm:py-24">
        <div class="container-page grid grid-cols-1 gap-6 lg:grid-cols-2">
            <div id="devices" class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-10">
                <p class="eyebrow"><x-lucide-smartphone class="size-3.5" /> Any device</p>
                <h2 class="mt-4 text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl">Phones, tablets, laptops. No app needed.</h2>
                <p class="mt-3 leading-7 text-ink-600">Meetly runs in modern browsers. Guests open your link and join without creating an account. Hosts can run a meeting from a phone, too.</p>
                <div class="mt-8 grid grid-cols-3 gap-3 text-center text-sm font-semibold text-ink-700">
                    <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100"><x-lucide-smartphone class="mx-auto size-7 text-brand-600" /><p class="mt-2">Phone</p></div>
                    <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100"><x-lucide-tablet class="mx-auto size-7 text-brand-600" /><p class="mt-2">Tablet</p></div>
                    <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100"><x-lucide-laptop class="mx-auto size-7 text-brand-600" /><p class="mt-2">Computer</p></div>
                </div>
            </div>
            <div id="payments" class="relative overflow-hidden rounded-3xl bg-ink-950 p-7 text-white shadow-lift sm:p-10">
                <div aria-hidden="true" class="absolute -right-16 -bottom-24 size-72 rounded-full bg-accent-500/25 blur-3xl"></div>
                <p class="relative inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-bold tracking-wide text-brand-200 uppercase ring-1 ring-white/15"><x-lucide-wallet class="size-3.5" /> Payments</p>
                <h2 class="relative mt-4 text-2xl font-extrabold tracking-tight sm:text-3xl">Pay with GCash or PayPal, in pesos</h2>
                <p class="relative mt-3 leading-7 text-ink-300">Buy a month or a year and you're done. Nothing renews by itself, so you are never charged by surprise. When a plan ends, your account simply goes back to Free.</p>
                <div class="relative mt-8 grid grid-cols-2 gap-3">
                    <div class="rounded-2xl bg-white/5 p-4 ring-1 ring-white/10">
                        <p class="text-lg font-extrabold text-[#3d8bfd]">GCash</p>
                        <p class="mt-1 text-sm text-ink-400">Send, upload the receipt, done</p>
                    </div>
                    <div class="rounded-2xl bg-white/5 p-4 ring-1 ring-white/10">
                        <p class="text-lg font-extrabold text-[#5fb2ff]">PayPal</p>
                        <p class="mt-1 text-sm text-ink-400">PayPal balance or card</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <x-marketing.cta title="See it for yourself. It's free." />
</x-layouts.marketing>
