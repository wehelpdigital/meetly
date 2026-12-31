@use('App\Services\Meet\WebinarStage')
@use('App\Support\Plans')
@use('App\Support\WebinarTime')
@php
    $standardMax = (int) config('plans.standard_room_max', 10);
    $free = $plans['free'];
    $starter = $plans['starter'];
    $smallestPack = collect($storagePacks)->sortBy('mb')->first();
    $everyPlan = 'Every plan';
    $onStarter = $starter['name'] . ' plan';
    $teamPack = \App\Support\TeamPack::pricing();
@endphp
<x-layouts.marketing
    title="Features: Studio, Going Live, Video Editor · LemonJuice.io"
    description="Watch LemonJuice at work: a studio that replaces OBS, going live, selling on screen, video and sound editors, a converter, and contacts with analytics."
    :canonical="route('features')"
    :schema="$schema">

    <x-marketing.page-hero crumb="Features" eyebrow="Features"
        title="Everything you can create, <span class='text-zest'>in one place</span>"
        lead="LemonJuice covers the whole show: the invite and the join form, the live call with a studio, going live, selling on screen, and the video you post after. Watch each part at work below. Nearly all of it is on every plan, {{ $free['name'] }} included; live streaming, products on screen, AI clips and notes, breakout rooms, pre-recorded webinars and customer analytics come with {{ $starter['name'] }}.">
        <a href="{{ route('register') }}" class="btn btn-lg btn-primary">Start free <x-lucide-arrow-right class="size-5" /></a>
        <a href="{{ route('compare') }}" class="btn btn-lg btn-light"><x-lucide-scale class="size-5 text-brand-600" /> Compare with other apps</a>
        <x-slot:below>
            <nav aria-label="On this page" class="mx-auto mt-12 flex max-w-5xl flex-wrap justify-center gap-2">
                @foreach (array_filter(['studio' => 'Live Studio', 'bumpers' => 'Bumpers', 'streaming' => 'Live streaming', 'products' => 'Sell on screen', 'editor' => 'Video editor', 'ai-clips' => 'AI clips', 'converter' => 'Video converter', 'sound-editor' => 'Sound editor', 'decks' => 'Slides', 'polls' => 'Polls & Q&A', 'webinars' => 'Webinars', 'join-forms' => 'Join forms', 'attendance' => 'Attendance & certificates', 'webhooks' => 'Webhooks', 'contacts' => 'Contacts (CRM)', 'analytics' => 'Customer analytics', 'bookings' => 'Booking pages', 'recording' => 'Recording', 'meetings' => 'HD meetings', 'collab' => 'Breakout rooms & AI notes', 'remote' => 'Remote control', 'branding' => 'Your brand', 'teams' => 'Team accounts', 'devices' => 'Any device', 'looks' => 'Light & dark'], fn ($label, $id) => $id !== 'teams' || $teamPack['enabled'], ARRAY_FILTER_USE_BOTH) as $id => $label)
                    <a href="#{{ $id }}" class="rounded-full bg-white px-4 py-2 text-sm font-semibold text-ink-700 shadow-soft ring-1 ring-ink-100 hover:text-ink-950 hover:ring-lemon-300">{{ $label }}</a>
                @endforeach
            </nav>
        </x-slot:below>
    </x-marketing.page-hero>

    {{-- Live Studio + bumpers --}}
    <section class="relative isolate overflow-hidden bg-ink-950 py-16 text-white sm:py-24" aria-labelledby="studio-title">
        <div aria-hidden="true" class="absolute -top-40 -right-20 -z-10 size-[32rem] rounded-full bg-lemon-400/20 blur-3xl"></div>
        <div class="container-page">
            <x-marketing.feature-show id="studio" icon="wand-sparkles" eyebrow="Live Studio" :plan="$everyPlan" dark
                title="A studio that replaces OBS"
                lead="Scenes, sources, layers and an audio mixer, right inside the meeting. Everyone sees the same show, and the recording looks exactly like it. No OBS, no virtual camera, nothing to install."
                video="studio" video-label="Live Studio in a meeting">
                <a href="{{ route('studio') }}" class="mt-8 inline-flex items-center gap-2 font-bold text-white underline decoration-lemon-400 underline-offset-4 hover:decoration-white">Tour the Live Studio <x-lucide-arrow-right class="size-4" /></a>
                <x-slot:fallback><x-marketing.studio-mockup /></x-slot:fallback>
            </x-marketing.feature-show>
            <ul class="reveal-group mt-14 grid grid-cols-2 gap-3 sm:gap-4 md:grid-cols-3 lg:grid-cols-5">
                @foreach ([
                    ['clapperboard', 'Scenes', 'Build scenes ahead, then switch with a cut, a fade or a bumper'],
                    ['move', 'Sources anywhere', 'Place and resize cameras, screens, images, video and text'],
                    ['layers', 'Layers', 'Stack sources, lock them, fade them, hide them'],
                    ['sliders-horizontal', 'Audio mixer', 'A fader and level meter for every voice, clip and song'],
                    ['mic', 'Extra inputs', 'Add a second camera or microphone to your mix'],
                    ['palette', 'Branding kit', 'Your logo and brand colours, one click away'],
                    ['layout-template', 'Scene templates', 'Save a look once, reuse it in every room'],
                    ['type', 'Lower thirds & banners', 'Names, titles, headlines and tickers'],
                    ['image', 'Backgrounds & blur', 'Blur your room or swap it for a background'],
                    ['party-popper', 'Effects & sound', 'Soundboard, music, confetti, frames, 100 fun effects and occasion packs'],
                ] as [$icon, $title, $text])
                    <li class="rounded-2xl bg-white/5 p-4 ring-1 ring-white/10 sm:p-5">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-6 text-lemon-300" />
                        <p class="mt-3 font-bold">{{ $title }}</p>
                        <p class="mt-1 text-sm leading-6 text-ink-400">{{ $text }}</p>
                    </li>
                @endforeach
            </ul>
            <x-marketing.feature-show id="bumpers" icon="clapperboard" eyebrow="Bumpers" :plan="$everyPlan" dark reverse class="mt-20 sm:mt-28"
                title="Scene changes that look like TV"
                lead="Pick Bumper as the way scenes change, and a short video plays as you switch: your intro, a sponsor's sting or a countdown. Your guests see it, and so do your recording and your live stream."
                :points="[
                    'Up to 8 bumpers in a meeting, each up to 30 seconds, with or without their sound',
                    'Give each scene its own way in: a cut, a fade or a bumper of its own',
                    'You choose the moment in the bumper when the new scene appears behind it',
                    'Bumpers can also go before and after the clips you cut in the video editor',
                ]"
                video="bumpers" video-label="Switching scenes with a bumper" />
        </div>
    </section>

    {{-- Live streaming --}}
    <section class="py-16 sm:py-24" aria-labelledby="streaming-title">
        <div class="container-page">
            <x-marketing.feature-show id="streaming" icon="radio" eyebrow="Live streaming" :plan="$onStarter"
                title="Go live on Facebook, YouTube and TikTok"
                lead="Send your meeting or webinar, studio effects and all, to your Page, your channel or any RTMP address. Your followers watch where they already are, and their comments come back to you."
                :points="[
                    'Facebook Pages, YouTube channels, TikTok and custom RTMP, more than one at a time',
                    'Facebook and YouTube comments arrive in the meeting: read them, put one on screen with a look and an animation, keep banned words off',
                    'Schedule a live ahead and LemonJuice makes the YouTube broadcast and the Facebook live for you',
                    'Runs through LemonJuice Streamer, a small Windows app, so you need no OBS',
                    'Comes with ' . $starter['name'] . ', and it needs no webinar time',
                ]"
                video="golive" video-label="Going live with comments on screen" />
        </div>
    </section>

    {{-- Selling --}}
    <section class="bg-lemon-50/60 py-16 sm:py-24" aria-labelledby="products-title">
        <div class="container-page">
            <x-marketing.feature-show id="products" icon="shopping-bag" eyebrow="Sell on screen" :plan="$onStarter" reverse
                title="Sell while you talk"
                lead="Put a product on screen with its picture, price and a Buy now button. People click it right on the stage, and anyone who comments its code gets the link."
                :points="[
                    'An old price struck through, a discount badge and a sale that ends with a countdown',
                    'Stock on the card that turns into a <strong>Sold out</strong> stamp',
                    'Comment codes: the link goes out by chat card, by e-mail or as a reply under the Facebook comment',
                    'Every click goes through a link LemonJuice counts',
                    'Reports with charts: clicks and codes by day, product, source and meeting, and who clicked, as CSV',
                    'In a pre-recorded webinar, products and banners can show by themselves at the times you set',
                ]"
                video="products" video-label="A product on screen with a Buy now button" />
        </div>
    </section>

    {{-- Video editor + AI clips --}}
    <section class="py-16 sm:py-24" aria-labelledby="editor-title">
        <div class="container-page">
            <x-marketing.feature-show id="editor" icon="scissors" eyebrow="Video editor" :plan="$everyPlan"
                title="A video editor in your browser"
                lead="Open a recording, or any video on your computer, and make it ready to post. Your files stay on your computer; LemonJuice never holds them."
                :points="[
                    'Cut, trim and close the gaps; cut out every silence in one go',
                    'Stack videos, pictures, text, music and sound on layers; add titles, logos, filters, colours and transitions',
                    'Talk over it with your own voice, detach the audio, blur a name or a face, crop a layer right on the picture',
                    'Make it tall in one click, or auto cut it into parts at the pauses, with bumpers, sized for Reels, Shorts and TikTok',
                    'Save an MP4 or WebM at the file size you pick, or send it to your YouTube channel, Google Drive or Dropbox',
                ]"
                video="editor" video-label="Editing a recording on the timeline" />
            <x-marketing.feature-show id="ai-clips" icon="sparkles" eyebrow="AI clips" :plan="$onStarter" reverse class="mt-20 sm:mt-28"
                title="The best moments, picked for you"
                lead="The AI goes through your whole video and picks the parts worth posting, cut to fit Reels, Shorts and TikTok. Ask for a few, or keep every good one."
                :points="[
                    'Tall, square or wide with everyone in view: each person in a call kept and cropped cleanly, or follow the speaker',
                    'A bumper before or after every clip, if you like',
                    'Each clip gets a title, a caption and hashtags, written in the tone, voice and goal you pick',
                    'Save the ones you want to a folder, then post or schedule each one on YouTube or Facebook',
                    'The words are heard on your own computer; use LemonJuice’s AI, your own Claude or Gemini key, or a free AI on your computer',
                    $starter['name'] . ': ' . number_format($starter['transcriptionMinutes']) . ' AI credits a month, one for each minute of video read',
                ]"
                video="ai-clips" video-label="AI clips picking the best moments" />
        </div>
    </section>

    {{-- Video converter + sound editor --}}
    <section class="bg-lemon-50/60 py-16 sm:py-24" aria-labelledby="converter-title">
        <div class="container-page">
            <x-marketing.feature-show id="converter" icon="shrink" eyebrow="Video converter" :plan="$everyPlan"
                title="Make any video smaller, or change its format"
                lead="Drop in a recording or any video from your computer and choose how small it should be. It is converted right in your browser, so even a big file never leaves your computer."
                :points="[
                    'Smallest, Balanced or High quality, or the size it must fit under, such as 25 MB for an e-mail',
                    'MP4, WebM, MOV or MKV, or only the sound as M4A, Ogg or WAV',
                    'A smaller picture or frame rate if you like, and several files in one go',
                    'In the video editor too: pick the file size and format when you save, or press Make it smaller',
                    '<strong>Make smaller</strong> next to each video on your Recordings page',
                ]"
                video="converter" video-label="Making a recording smaller" />
            <x-marketing.feature-show id="sound-editor" icon="audio-waveform" eyebrow="Sound editor" :plan="$everyPlan" reverse class="mt-20 sm:mt-28"
                title="Record and edit your own sounds"
                lead="Record your voice, cut it, clean it up and add effects on a timeline with as many tracks as you need. Then use the sound in your meetings and your videos."
                :points="[
                    'Record from your microphone with a 3, 2, 1 count-in and a level meter, while the other tracks play',
                    'Cut, copy, paste, split, fade in and out, insert silence, and set each clip’s volume',
                    'Effects: EQ, noise reduction, echo, reverb, pitch and speed, and voice changers',
                    'Make a sound from nothing with the sound makers and a synth',
                    'Save it as WAV, M4A, Ogg or WebM, or to <strong>My sounds</strong> for the sound board in meetings and the video editor',
                ]"
                video="sound-editor" video-label="Recording and editing a sound" />
        </div>
    </section>

    {{-- Slides --}}
    <section class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="decks-title">
        <div class="container-page">
            <x-marketing.feature-show id="decks" icon="gallery-horizontal-end" eyebrow="Slides" :plan="$everyPlan"
                title="Slides, made right here"
                lead="Make a deck in LemonJuice and put it on the stage. Everyone sees the same slide, and anyone can open it full size on their own screen."
                :points="[
                    '200 layouts and 200 ready templates, wide, tall, square, 4:5, classic or your own size',
                    'Pictures, icons, GIFs, tables, charts, moving backgrounds and 33 transitions',
                    'Present with the arrow keys; webinar viewers can expand the slides too',
                    'Use a deck as a layer in the video editor, with the seconds for each slide',
                    'PowerPoint, Keynote and Google Slides decks can still go on the stage',
                ]"
                video="decks" video-label="Making a deck and showing it on stage" />
        </div>
    </section>

    {{-- Polls & Q&A --}}
    <section class="py-16 sm:py-24" aria-labelledby="polls-title">
        <div class="container-page">
            <x-marketing.feature-show id="polls" icon="chart-column-big" eyebrow="Polls & Q&A" :plan="$everyPlan" reverse
                title="Polls, quizzes and questions on screen"
                lead="Ask the room, show the answers as they come in, and turn a quiz into a game with a leaderboard."
                :points="[
                    'Polls, and quizzes with the right answer and a leaderboard',
                    'Results on the stage for everyone, and in the recording too',
                    'Guests send questions; you pick which one goes on screen',
                    'Make polls ahead on the meeting page, then export the results and questions as CSV',
                    'Webinar audiences answer from their browser',
                ]"
                video="polls" video-label="A quiz with a leaderboard" />
        </div>
    </section>

    {{-- Webinars --}}
    <section id="webinars" class="scroll-mt-20 py-16 sm:py-24" aria-labelledby="webinars-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div>
                <p class="eyebrow"><x-lucide-presentation class="size-3.5" /> Webinars</p>
                <h2 id="webinars-title" class="mt-4 text-3xl heading-display text-balance text-ink-900 sm:text-4xl">Webinars you only pay for when you run one</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">Speakers are on stage; everyone else watches in their browser, chats and reacts. Up to {{ $webinar['maxPeople'] }} people for {{ WebinarTime::offer() }}, on any plan, with no monthly add-on. The price is the same however many people come, and the time you don't use stays for your next webinar.</p>
                <a href="{{ route('pricing') }}#webinar-time" class="btn btn-primary mt-8">Work out the cost <x-lucide-arrow-right class="size-4" /></a>
            </div>
            <ul class="reveal-group grid grid-cols-1 gap-4 sm:grid-cols-2">
                @foreach ([
                    ['presentation', 'A stage for ' . WebinarStage::SEATS, 'Hosts and guests talk, show their camera and share their screen, ' . WebinarStage::SEATS . ' at a time. Practise before you go on air, for free.'],
                    ['video-off', 'A calm audience', 'The audience opens the link, types a name and watches, a few seconds behind the stage. Nobody talks over the speakers.'],
                    ['hand', 'Raise a hand', 'Let people up to talk yourself, or let the line move by itself: the next hand gets the next free seat.'],
                    ['message-square', 'Chat & reactions', 'Questions and reactions from everyone, live on the stage if you like.'],
                    ['chart-column-big', 'Polls & questions', 'Polls, quizzes and questions reach the audience in their browser, and the answers come back to you.'],
                    ['code-xml', 'On your own website', 'Put the webinar, with its join form, on your website with a few lines of code.'],
                ] as [$icon, $title, $text])
                    <li class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
                        <span class="grid size-10 place-items-center rounded-xl bg-lemon-100 text-ink-900 ring-1 ring-lemon-200"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
                        <h3 class="mt-4 font-bold text-ink-900">{{ $title }}</h3>
                        <p class="mt-1 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </li>
                @endforeach
            </ul>
        </div>
        <div class="container-page mt-20 sm:mt-28">
            <x-marketing.feature-show id="recorded-webinars" icon="film" eyebrow="Pre-recorded webinars" :plan="$onStarter" reverse
                title="Webinars that run themselves"
                lead="Pick a video and a time. It plays for everyone as if it were live, with the chat open, and people who come late join in the middle."
                :points="[
                    'Products and banners can show by themselves at the times you set',
                    'The same join form, reminders and attendance as a live webinar',
                    'Put it on your own website with its join form, in a few lines of code',
                ]"
                video="recorded-webinar" video-label="A pre-recorded webinar playing with chat" />
        </div>
        <div class="container-page mt-16">
            <h3 class="text-center text-2xl font-extrabold tracking-tight text-balance text-ink-900">Should it be a meeting or a webinar?</h3>
            <p class="mx-auto mt-3 max-w-2xl text-center leading-7 text-ink-600">Each has its own page in LemonJuice, so you always know which one you are making.</p>
            <x-marketing.meeting-or-webinar class="mx-auto mt-8 max-w-5xl" />
        </div>
    </section>

    {{-- Join forms, attendance, certificates, webhooks --}}
    <section class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="registration-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Join forms & attendance" id="registration-title"
                title="Know who is coming, and who came"
                lead="Ask a few questions before people join a scheduled meeting or webinar, remind them before it starts, and take the list with you after. Instant meetings skip the form, so a quick call stays quick." />
            <div class="mt-16 space-y-20 sm:space-y-28">
                <x-marketing.feature-show id="join-forms" icon="clipboard-list" eyebrow="Join forms" :plan="$everyPlan"
                    title="Your own join form and reminders"
                    :points="[
                        'Name and e-mail, an optional or required phone number, and up to 10 questions of your own: short answer, paragraph, dropdown or checkbox',
                        'Reminders a week, a day, 3 hours, 1 hour or 15 minutes before, in each person’s time zone, with their own join link',
                        'The confirmation adds the meeting to their calendar; repeating meetings remind people before every date',
                        'Send people to your own page after they sign up: a welcome video, a payment page or a group chat',
                        'Your logo and colours on the form and the e-mails',
                    ]"
                    video="join-form" video-label="Building a join form, then signing up as a guest" />
                <x-marketing.feature-show id="attendance" icon="users-round" eyebrow="Attendance & certificates" :plan="$everyPlan" reverse
                    title="Who signed up, who came, and for how long"
                    :points="[
                        'Everyone who registered and everyone who came in, with join and leave times for each session',
                        'Every answer from the join form, and who clicked your products',
                        'Download registrations and attendance as CSV, ready for Excel or Google Sheets',
                        '<strong>Certificates of attendance</strong> go out by themselves after each session: 12 designs, 13 paper sizes, and your own rule, such as 45 minutes or 80% of the time',
                    ]"
                    video="attendees" video-label="A meeting report with attendance" />
                <x-marketing.feature-show id="webhooks" icon="webhook" eyebrow="Webhooks" :plan="$everyPlan"
                    title="Send every sign-up to your other apps"
                    lead="Paste a webhook address on a meeting or a booking page, and LemonJuice sends each event as it happens. No developer account, no app to build."
                    :points="[
                        'Sign-ups, people joining, bookings made and cancelled, and a test button',
                        'Works with Zapier, Make, n8n or your own app',
                        'Signed with your own secret, so your app knows it came from LemonJuice',
                    ]"
                    video="webhooks" video-label="Adding a webhook and sending a test" />
            </div>
        </div>
    </section>

    {{-- Contacts + customer analytics --}}
    <section class="bg-lemon-50/60 py-16 sm:py-24" aria-labelledby="contacts-title">
        <div class="container-page">
            <x-marketing.feature-show id="contacts" icon="contact-round" eyebrow="Contacts (CRM)" :plan="$everyPlan"
                title="Everyone who signs up, saved as a contact"
                lead="Each person who registers, books a call or joins with their e-mail lands in your contacts by themselves, with their join form answers and a tag for the meeting they came to. No spreadsheet to keep up."
                :points="[
                    'Join form answers saved as contact fields, matched the way you choose',
                    'A tag for each meeting or webinar by itself, plus tags you pick or make in its <strong>Contacts</strong> step',
                    'Each person’s timeline: when they signed up, joined and left, what they clicked, the codes they typed, their poll answers and questions',
                    'Search, filter by tag or meeting, tag many people at once, and bring them in or take them out as CSV',
                    'Booking pages fill your contacts too',
                ]"
                video="contacts" video-label="A contact with tags and a timeline" />
            <x-marketing.feature-show id="analytics" icon="chart-line" eyebrow="Customer analytics" :plan="$onStarter" reverse class="mt-20 sm:mt-28"
                title="See who is really interested"
                lead="LemonJuice turns what people did in your meetings and webinars into a score and charts, so you know whom to follow up first."
                :points="[
                    'An engagement score from 0 to 100 for each person: how long they stayed, whether they came back, took part, clicked a product or typed its code',
                    'Quiet, Interested, Engaged or Very engaged, so the people to call first stand out',
                    'From signing up to buying: how many came, stayed half or more, clicked a product and typed its code',
                    'When people arrive, how the audience went through your last meeting, and who keeps coming back',
                    'Your best meetings and webinars, and which products each tag of contacts likes',
                    'Groups to reach in one click, such as people who signed up but never came',
                    'On each meeting’s People tab, a timeline of when every person joined and left',
                ]"
                video="analytics" video-label="Customer analytics for a webinar" />
        </div>
    </section>

    {{-- Booking pages --}}
    <section class="py-16 sm:py-24" aria-labelledby="bookings-title">
        <div class="container-page">
            <x-marketing.feature-show id="bookings" icon="calendar-check" eyebrow="Booking pages" :plan="$everyPlan" reverse
                title="Let people book you, in their time. See it in yours."
                lead="Share one link. Clients see your free times in their own time zone and pick one; LemonJuice makes the meeting and puts it on your list in Philippine time. No more “is that your 3 PM or mine?”"
                :points="[
                    'Your weekly hours, breaks between calls, notice time and how far ahead people can book',
                    \App\Services\Calendar\CalendarLinks::app() ? 'No double bookings: taken times, your other meetings and the busy times in your Google Calendar are skipped, and each booking is added to it' : 'No double bookings: taken times and your other meetings are skipped',
                    'Your brand on the page, your questions on the form',
                    'Confirmation and reminder e-mails for both of you, each in their own time',
                ]"
                video="booking" video-label="Booking a call on a booking page">
                <x-slot:fallback>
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
                </x-slot:fallback>
            </x-marketing.feature-show>
        </div>
    </section>

    {{-- Recording --}}
    <section class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="recording-title">
        <div class="container-page">
            <x-marketing.feature-show id="recording" icon="circle-dot" eyebrow="Recording" :plan="$everyPlan"
                title="Record the show, right in your browser"
                lead="The host presses Record and LemonJuice captures the stage exactly as everyone sees it, studio effects included, with every voice, the music and the sound effects mixed in."
                :points="array_values(array_filter([
                    'Saved as an MP4 in a folder you choose on your own computer. LemonJuice never uploads it or keeps a copy.',
                    \App\Services\Cloud\CloudSave::offered() ? 'Connect your Google Drive or Dropbox and a copy goes there too, straight from your browser.' : null,
                    'Written to your computer as it records: a crash or a closed tab costs seconds, not the meeting.',
                    'Your Recordings page lists each one with its meeting, date and length, ready for the video editor.',
                    'On ' . $free['name'] . ' the video shows a small LemonJuice mark; on ' . $starter['name'] . ' it does not.',
                ]))"
                video="recording" video-label="Recording a meeting">
                <x-slot:fallback>
                    <div class="relative overflow-hidden rounded-3xl shadow-lift ring-1 ring-ink-100">
                        <x-marketing.photo src="images/marketing/podcaster-home-studio.webp" alt="A host recording a show at home with a microphone, headphones and a laptop" class="aspect-[4/3] w-full" />
                        <span class="absolute top-4 left-4 flex items-center gap-2 rounded-full bg-red-600 px-3 py-1 text-xs font-extrabold tracking-wider text-white shadow-lg"><span class="size-2 animate-pulse-dot rounded-full bg-white"></span> REC 24:10</span>
                    </div>
                </x-slot:fallback>
            </x-marketing.feature-show>
        </div>
    </section>

    {{-- HD meetings --}}
    <section id="meetings" class="scroll-mt-20 py-16 sm:py-24" aria-labelledby="meetings-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div class="relative">
                <div class="overflow-hidden rounded-3xl shadow-lift ring-1 ring-ink-100">
                    <x-marketing.photo src="images/marketing/hybrid-office-meeting.webp" alt="Coworkers around a conference table on a video call with a remote colleague on the wall screen" class="aspect-[4/3] w-full" />
                </div>
                <div class="absolute -bottom-6 left-4 flex items-center gap-3 rounded-2xl bg-white p-3 pr-5 shadow-lift ring-1 ring-ink-100 sm:left-8">
                    <span class="grid size-10 place-items-center rounded-xl bg-brand-50 text-brand-600"><x-lucide-door-open class="size-5" /></span>
                    <span><span class="block text-sm font-bold text-ink-900">Ana is in the lobby</span><span class="block text-xs text-ink-500">Let her in when you're ready</span></span>
                </div>
            </div>
            <div>
                <p class="eyebrow"><x-lucide-video class="size-3.5" /> HD meetings</p>
                <h2 id="meetings-title" class="mt-4 text-3xl heading-display text-balance text-ink-900 sm:text-4xl">Video calls that just work, on any connection</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">Meetings of up to {{ $standardMax }} people connect browser to browser, so there is hardly any delay. No meeting is cut off in the middle. For a bigger audience, run a webinar for up to {{ $webinar['maxPeople'] }}.</p>
                <ul class="reveal-group mt-8 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    @foreach ([
                        ['party-popper', 'Fun filters & beauty', 'Smooth away spots and redness, or try on hats, cat ears, shades and Christmas and New Year looks from 120 filters that follow your face.'],
                        ['message-square', 'Chat', 'Send links and notes, and pin a message on the stage.'],
                        ['smile', 'Reactions', 'Quick reactions float across the stage for everyone.'],
                        ['presentation', 'Present slides', 'Show a LemonJuice deck, or PowerPoint, Keynote and Google Slides, on the stage. Anyone can expand a shared screen or deck to fill their own screen.'],
                        ['door-open', 'Lobby & lock', 'Guests wait until you let them in, and one click locks the meeting so nobody new can join.'],
                        ['users', 'Up to ' . $standardMax . ' people', 'Everyone sees and hears everyone. ' . $free['name'] . ' is for 1-on-1 meetings, ' . Plans::monthlyLabel($free['monthlyMinutes']) . '; ' . $starter['name'] . ' holds ' . $starter['maxParticipants'] . ', with no monthly limit.'],
                    ] as [$icon, $title, $text])
                        <li class="flex gap-3">
                            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-lemon-100 text-ink-900 ring-1 ring-lemon-200"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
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
                title="Draw, split into groups and keep notes without leaving the call"
                lead="The things you reach for in every working session are built in. The whiteboard, screen sharing, files and the mini window are on every plan, {{ $free['name'] }} included; breakout rooms and AI notes come with {{ $starter['name'] }}." />
            <ul class="reveal-group mx-auto mt-12 grid max-w-5xl grid-cols-1 gap-5 md:grid-cols-3">
                @foreach ([
                    ['pen-line', 'Whiteboard', 'Open a shared board on the stage. Draw and highlight in colour, erase and undo, and save the board as a picture. Everyone sees each stroke as it happens, and you decide whether guests can draw.'],
                    ['monitor-up', 'Screen sharing', 'Share a tab with its sound, a window or your whole screen. Hosts choose whether guests may share too, and anyone can be let in to control a shared screen.'],
                    ['paperclip', 'File sharing', 'Send a PDF, a deck or a photo in the chat, up to 25 MB. Files are kept with the meeting, so you can download or delete them later.'],
                    ['split', 'Breakout rooms', 'Split the meeting into up to ' . \App\Services\Meet\MeetBreakouts::MAX_ROOMS . ' smaller rooms: shared out at random, picked by you, or chosen by each person. Set a timer, write to every room at once, see who asks for help, and bring everyone back in one click.'],
                    ['notebook-pen', 'AI notes', 'Turn on notes and what people say is written down as they talk. After the meeting, the AI writes a summary, the decisions, the things to do and the open questions, kept on the meeting’s page. 1 AI credit for every 10 minutes.'],
                    ['picture-in-picture-2', 'Mini window', 'Keep the meeting in a small window on top of your other tabs and apps, so you still see who is talking. In Chrome and Edge it has buttons for your microphone, camera and hand, and opens by itself when you leave the tab.'],
                ] as [$icon, $title, $text])
                    <li class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100">
                        <span class="grid size-11 place-items-center rounded-2xl bg-lemon-100 text-ink-900 ring-1 ring-lemon-200"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
                        <h3 class="mt-4 font-extrabold text-ink-900">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </li>
                @endforeach
            </ul>
            <p class="mt-6 text-center text-sm text-ink-500">Shared files count toward your storage: {{ collect($plans)->map(fn ($p) => Plans::storageLabel($p['storageMb']) . ' on ' . $p['name'])->implode(', ') }}.@if ($smallestPack) Need more? <a href="{{ route('pricing') }}#storage" class="font-semibold text-brand-700 hover:underline">Storage packs</a> start at {{ \App\Support\Currency::price($smallestPack) }} for {{ $smallestPack['label'] }}.@endif</p>
        </div>
    </section>

    {{-- Remote control --}}
    <section class="py-16 sm:py-24" aria-labelledby="remote-title">
        <div class="container-page">
            <x-marketing.feature-show id="remote" icon="mouse-pointer-click" eyebrow="Remote control" :plan="$everyPlan" reverse
                title="Use their screen, once they say yes"
                lead="Set something up for a client, fix a teammate's settings or walk a student through an app on their own computer. You see the screen they share, and when they let you, your mouse and keyboard work on it."
                :points="[
                    'Click <strong>Control</strong> on a shared screen to ask. They choose <strong>Not now</strong> or let you in.',
                    'Click, scroll, drag and type on their screen. A Keys panel sends what a browser keeps for itself, such as the Windows key, Alt + Tab and Task Manager.',
                    'They stay in charge: moving their own mouse pauses you, and Stop ends it on either side.',
                    'The person sharing uses LemonJuice Remote Control, a small Windows app that installs nothing and asks once more before you start.',
                    'Hosts can always ask, and choose whether guests may ask too.',
                ]">
                <x-slot:fallback>
                    <div class="relative sm:pb-10">
                        <div class="overflow-hidden rounded-3xl bg-ink-950 shadow-lift ring-1 ring-ink-950/10" role="img" aria-label="Mark controlling a shared screen, with the bar that lets its owner stop it">
                            <div class="flex items-center gap-1.5 border-b border-white/10 px-4 py-2.5" aria-hidden="true">
                                <span class="size-2.5 rounded-full bg-accent-500"></span>
                                <span class="size-2.5 rounded-full bg-lemon-400"></span>
                                <span class="size-2.5 rounded-full bg-brand-500"></span>
                                <span class="ml-3 truncate rounded-full bg-white/10 px-3 py-0.5 text-[11px] font-semibold text-ink-300">Your shared screen</span>
                            </div>
                            <div class="relative aspect-[16/10] bg-ink-800 p-5 sm:p-7" aria-hidden="true">
                                <div class="h-full w-4/5 overflow-hidden rounded-xl bg-white shadow-lift">
                                    <div class="flex items-center gap-2 border-b border-ink-100 px-4 py-2.5">
                                        <span class="h-2 w-16 rounded-full bg-ink-200"></span>
                                        <span class="ml-auto h-2 w-8 rounded-full bg-ink-100"></span>
                                    </div>
                                    <div class="space-y-3 p-4">
                                        @foreach (['w-3/4', 'w-1/2', 'w-2/3'] as $width)
                                            <div class="flex items-center gap-3"><span class="size-4 rounded bg-ink-100"></span><span class="h-2 {{ $width }} rounded-full bg-ink-100"></span></div>
                                        @endforeach
                                        <div class="flex items-center gap-3"><span class="grid size-4 place-items-center rounded bg-brand-600 text-white"><x-lucide-check class="size-3" /></span><span class="h-2 w-2/5 rounded-full bg-ink-300"></span></div>
                                        <span class="mt-2 hidden rounded-lg bg-lemon-400 px-3 py-1.5 text-[11px] font-bold text-ink-950 sm:inline-block">Save settings</span>
                                    </div>
                                </div>
                                <span class="absolute top-[58%] left-[34%] flex items-start gap-1">
                                    <x-lucide-mouse-pointer-2 class="size-6 fill-lemon-400 text-ink-950" />
                                    <span class="mt-4 rounded-full bg-lemon-400 px-2 py-0.5 text-[11px] font-bold text-ink-950 shadow-pop">Mark</span>
                                </span>
                                <span class="absolute right-4 bottom-4 flex items-center gap-2 rounded-xl bg-ink-950/90 py-1.5 pr-1.5 pl-3 text-[11px] font-semibold text-white shadow-lift ring-1 ring-white/10">
                                    <span class="size-2 animate-pulse-dot rounded-full bg-accent-500"></span> Mark is controlling your screen
                                    <span class="rounded-lg bg-white px-2 py-1 font-bold text-ink-950">Stop</span>
                                </span>
                            </div>
                        </div>
                        <div class="relative mx-4 -mt-6 max-w-xs rounded-2xl bg-white p-4 shadow-lift ring-1 ring-ink-100 sm:absolute sm:bottom-0 sm:left-8 sm:mx-0 sm:mt-0" aria-hidden="true">
                            <p class="flex items-center gap-2 text-sm font-bold text-ink-900"><x-lucide-shield-check class="size-4 text-brand-600" /> Mark wants to control your screen</p>
                            <p class="mt-1 text-xs leading-5 text-ink-500">Moving your own mouse pauses Mark. Stop ends it.</p>
                            <div class="mt-3 flex gap-2 text-xs font-bold">
                                <span class="rounded-lg px-3 py-1.5 text-ink-600 ring-1 ring-ink-200">Not now</span>
                                <span class="rounded-lg bg-lemon-400 px-3 py-1.5 text-ink-950">Let Mark control</span>
                            </div>
                        </div>
                    </div>
                </x-slot:fallback>
            </x-marketing.feature-show>
        </div>
    </section>

    {{-- Your brand --}}
    <section id="branding" class="scroll-mt-20 bg-ink-50/70 py-16 sm:py-24" aria-labelledby="branding-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div>
                <p class="eyebrow"><x-lucide-palette class="size-3.5" /> Your brand</p>
                <h2 id="branding-title" class="mt-4 text-3xl heading-display text-balance text-ink-900 sm:text-4xl">Your logo and colours, from the invite to the meeting</h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">People who join your meetings and webinars see your business, not ours. Add your logo once, pick a colour theme or your own two colours, and LemonJuice uses them everywhere a guest looks.</p>
                <ul class="mt-6 space-y-3 text-ink-700">
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-brand-600" /> The join screen, registration form and thank-you page</li>
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-brand-600" /> Your booking pages and the e-mails guests get</li>
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-brand-600" /> Eight ready colour themes, or your own; light, dark or full-colour pages</li>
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
                    <p class="text-center text-xs text-ink-400">Meetings by LemonJuice</p>
                </div>
            </div>
        </div>
    </section>

    {{-- Team accounts --}}
    @if ($teamPack['enabled'])
    <section id="teams" class="scroll-mt-20 bg-lemon-50/60 py-16 sm:py-24" aria-labelledby="teams-title">
        <div class="container-page grid grid-cols-1 items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div>
                <p class="eyebrow"><x-lucide-users-round class="size-3.5" /> Team accounts</p>
                <h2 id="teams-title" class="mt-4 text-3xl heading-display text-balance text-ink-900 sm:text-4xl">Your whole team in one account, <span class="text-zest">each with their own login</span></h2>
                <p class="mt-4 text-lg leading-8 text-ink-600">Invite the people you work with by e-mail. They log in as themselves and work in your account: they run your meetings and webinars with their own name, and see the contacts, recordings and the rest you allow. {{ \App\Support\TeamPack::offer() }} for up to {{ \App\Support\TeamPack::seatsLabel() }}, on top of any plan.</p>
                <ul class="mt-6 space-y-3 text-ink-700">
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-brand-600" /> Tick what each person can open: meetings and webinars, bookings, contacts, recordings, video tools, decks, products, certificates</li>
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-brand-600" /> Billing, settings and the team stay yours alone</li>
                    <li class="flex gap-3"><x-lucide-check class="mt-0.5 size-5 shrink-0 text-brand-600" /> Someone in several teams picks where to work after logging in, and switches from the menu</li>
                </ul>
            </div>
            <div class="mx-auto w-full max-w-sm rounded-3xl bg-white p-5 shadow-lift ring-1 ring-ink-100" aria-hidden="true">
                <p class="px-1 text-xs font-bold tracking-wide text-ink-500 uppercase">Work in</p>
                <div class="mt-3 space-y-2">
                    @foreach ([['MR', 'Your own account', 'Mika Ramos', false], ['BC', 'Bayanihan Clinic', 'Meetings, contacts, recordings', true], ['LT', 'Luna Tutors', 'Meetings and webinars, bookings', false]] as [$initials, $name, $hint, $here])
                        <div @class(['flex items-center gap-3 rounded-2xl p-3', 'bg-lemon-50 ring-1 ring-lemon-300' => $here])>
                            <span @class(['grid size-10 shrink-0 place-items-center rounded-xl text-sm font-extrabold', 'bg-lemon-300 text-ink-950' => $loop->first, 'bg-ink-900 text-lemon-300' => ! $loop->first])>{{ $initials }}</span>
                            <span class="min-w-0 flex-1"><span class="block truncate text-sm font-bold text-ink-900">{{ $name }}</span><span class="block truncate text-xs text-ink-500">{{ $hint }}</span></span>
                            @if ($here)<x-lucide-check class="size-4 text-ink-900" />@endif
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </section>
    @endif

    {{-- Devices & repeating meetings --}}
    <section class="py-16 sm:py-24">
        <div class="reveal-group container-page grid grid-cols-1 gap-6 lg:grid-cols-2">
            <div id="devices" class="scroll-mt-28 rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-10">
                <p class="eyebrow"><x-lucide-smartphone class="size-3.5" /> Any device</p>
                <h2 class="mt-4 text-2xl heading-display text-ink-900 sm:text-3xl">Phones, tablets, laptops. No app needed.</h2>
                <p class="mt-3 leading-7 text-ink-600">LemonJuice runs in modern browsers. Guests open your link and join without creating an account. Hosts can run a meeting from a phone, too.</p>
                <div class="mt-8 grid grid-cols-3 gap-3 text-center text-sm font-semibold text-ink-700">
                    <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100"><x-lucide-smartphone class="mx-auto size-7 text-brand-600" /><p class="mt-2">Phone</p></div>
                    <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100"><x-lucide-tablet class="mx-auto size-7 text-brand-600" /><p class="mt-2">Tablet</p></div>
                    <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100"><x-lucide-laptop class="mx-auto size-7 text-brand-600" /><p class="mt-2">Computer</p></div>
                </div>
                <div id="looks" class="mt-6 flex scroll-mt-28 items-start gap-3 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                    <x-lucide-sun-moon class="size-6 shrink-0 text-brand-600" />
                    <p class="text-sm leading-6 text-ink-700"><strong class="text-ink-900">Light or dark, your pick.</strong> Choose Light, Dark or the same as your computer from the sun and moon button, and every page follows. The studio and the editors stay dark, as video tools usually are.</p>
                </div>
            </div>
            <div class="relative overflow-hidden rounded-3xl bg-ink-950 p-7 text-white shadow-lift sm:p-10">
                <div aria-hidden="true" class="absolute -right-16 -bottom-24 size-72 rounded-full bg-lemon-400/20 blur-3xl"></div>
                <p class="relative inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-bold tracking-wide text-lemon-200 uppercase ring-1 ring-white/15"><x-lucide-repeat class="size-3.5" /> Repeating meetings</p>
                <h2 class="relative mt-4 text-2xl heading-display sm:text-3xl">One link for the whole series</h2>
                <p class="relative mt-3 leading-7 text-ink-300">Repeat a class or a team call every day, every weekday, every week on the days you pick, every two weeks or every month. Reminders and follow-ups go out for each date, and you can skip a date or bring it back.</p>
                <ul class="relative mt-8 grid grid-cols-2 gap-3 text-sm font-semibold">
                    @foreach (['Daily or weekdays', 'Chosen weekdays', 'Every 2 weeks', 'Monthly'] as $repeat)
                        <li class="flex items-center gap-2 rounded-2xl bg-white/5 p-3.5 ring-1 ring-white/10"><x-lucide-check class="size-4 text-lemon-300" /> {{ $repeat }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    <x-marketing.cta title="See it for yourself. It's free." />
</x-layouts.marketing>
