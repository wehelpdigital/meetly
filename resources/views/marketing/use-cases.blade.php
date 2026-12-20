@use('App\Support\Plans')
@php
    $p = $plans;
    $big = (int) $pricing['maxPeople'];
    $bigWebinar = (int) $pricing['maxWebinarPeople'];
    $freeSize = (int) $pricing['freePeople'];
    $cases = [
        [
            'id' => 'teams',
            'icon' => 'briefcase',
            'eyebrow' => 'Teams & remote work',
            'title' => 'Stand-ups, client calls and all-hands that people actually catch up on',
            'text' => 'Run your daily huddle in a standard room with no time worries, bring the whole company together in a large room, and record the important ones so nobody has to ask "what did I miss?"',
            'points' => ['Unlimited meetings of up to ' . config('plans.standard_room_max', 10) . ' people on every paid plan', 'Screen sharing with tab audio for demos', 'A shared whiteboard and files in the chat', 'Lower thirds with names and roles for client-facing calls'],
            'plan' => $p['starter']['name'] . ' for small teams, plus credits for all-hands of up to ' . $big,
            'img' => 'team-video-conference',
            'alt' => 'A team in a colourful office on a video call with a remote colleague',
        ],
        [
            'id' => 'classes',
            'icon' => 'graduation-cap',
            'eyebrow' => 'Online classes & tutoring',
            'title' => 'Zoom-style online classes, recorded for students who miss them',
            'text' => 'Teach live with your slides on screen, use the hot-seat timer for recitations and quizzes, show a "Be right back" card at break time, and record the lesson for students who could not join.',
            'points' => ['Hot-seat timer for recitation, quizzes and oral exams', 'Lobby so only your students get in', 'Present your slides, and let students expand them to full screen', 'Each lesson recorded as an MP4 on your computer, ready to send to absentees'],
            'plan' => $p['starter']['name'] . ' for tutorials of up to ' . $p['starter']['maxParticipants'] . ', plus credits for full classes and webinars',
            'img' => 'online-class-student',
            'alt' => 'A student writing notes while her teacher explains a lesson on the laptop screen',
        ],
        [
            'id' => 'coaches',
            'icon' => 'heart-handshake',
            'eyebrow' => 'Coaches & consultants',
            'title' => 'Coaching sessions that look as professional as your advice',
            'text' => 'Show your name and credentials in a lower third, keep a timer running for structured sessions, and let clients book their next call from your own booking page.',
            'points' => ['Free plan for quick 1:1 calls of up to ' . Plans::minutesLabel($p['free']['maxMeetingMinutes']), 'Branded lower thirds and your logo on the stage', 'A booking page where clients pick a time', 'Sessions recorded on your own computer, never uploaded'],
            'plan' => $p['free']['name'] . ' to try, ' . $p['starter']['name'] . ' for longer sessions, booking pages and small groups',
            'img' => 'coach-video-call-sofa',
            'alt' => 'A coach in a blazer talking with three clients on a laptop video call',
        ],
        [
            'id' => 'freelancers',
            'icon' => 'calendar-check',
            'eyebrow' => 'Freelancers & meetups',
            'title' => 'Let clients book a call in their own time zone',
            'text' => 'Share your booking page instead of trading messages about schedules. A client in Sydney or New York picks a free slot in their own time; Meetly makes the meeting and puts it on your list in Philippine time, so nobody misses a call by an hour.',
            'points' => ['Booking pages with your weekly hours, breaks between calls and notice time', 'Times shown in each client’s zone and saved in yours', 'Your logo and colours on the booking and join pages', 'E-mail reminders for both of you, and a webhook to your CRM'],
            'plan' => $p['starter']['name'] . ' for booking pages, branding and reminders',
            'img' => 'freelancer-client-call',
            'alt' => 'A smiling freelancer taking notes on a tablet during a video call on her laptop',
        ],
        [
            'id' => 'podcasts',
            'icon' => 'mic',
            'eyebrow' => 'Podcasts & live shows',
            'title' => 'Record a remote podcast that looks like a studio show',
            'text' => 'Invite guests with a link, put everyone side by side with lower thirds, play your intro music and soundboard stingers live, and record the whole show as an MP4 on your computer, ready for your editing app.',
            'points' => ['Side-by-side and speaker layouts with your frame and banner', 'Intro music, applause and stingers mixed into the recording', 'Long episodes are fine: the file is written to your disk as you record', 'Nothing uploaded: the recording stays on your computer'],
            'plan' => $p['starter']['name'] . ' (no Meetly mark on recordings) for most shows',
            'img' => 'podcast-two-hosts',
            'alt' => 'Two podcast hosts laughing as they talk into studio microphones',
        ],
        [
            'id' => 'communities',
            'icon' => 'church',
            'eyebrow' => 'Churches & communities',
            'title' => 'Prayer meetings, Bible studies and org meetings that feel together',
            'text' => 'Bring your members together from anywhere, dress the stage for Simbang Gabi, Holy Week or a fiesta with an occasion pack, and record it for those who could not attend.',
            'points' => ['Philippine occasion packs for the whole liturgical and civic year', 'Background music for worship and reflection', 'Large rooms for congregations and alumni groups', 'Recordings saved on your computer for members abroad'],
            'plan' => $p['starter']['name'] . ', plus credits for groups larger than ' . $freeSize,
            'img' => 'musician-recording-session',
            'alt' => 'A woman playing an acoustic guitar while a camera records her',
        ],
        [
            'id' => 'memorials',
            'icon' => 'flower-2',
            'eyebrow' => 'Online wakes & memorials',
            'title' => 'Online wakes and funerals, so family far away can say goodbye',
            'text' => 'Not everyone can fly home in time. Bring relatives abroad and in the provinces into the lamay, the funeral Mass and the pasiyam with one link, keep your loved one’s photo, name and dates on the stage, and keep the recording for those who could not watch live.',
            'points' => ['Their photo, name and dates on the stage, with soft background music', 'Webinar mode keeps the room quiet: relatives raise a hand and the family brings each speaker up for a eulogy or a prayer', 'Up to ' . $bigWebinar . ' people watching, using credits only while more than ' . $freeSize . ' are in the room', 'A recording on your computer for relatives in other time zones'],
            'plan' => $p['starter']['name'] . ', plus credits for wakes and Masses with more than ' . $freeSize . ' people',
            'img' => 'online-memorial-flowers',
            'alt' => 'Lit candles, white flowers and a memorial wreath on an easel at a wake',
        ],
        [
            'id' => 'sellers',
            'icon' => 'store',
            'eyebrow' => 'Online sellers',
            'title' => 'Face-to-face selling, without the noise of a public live stream',
            'text' => 'Walk a buyer or a reseller group through your products on camera, answer questions live, and record the demo to post on your page later.',
            'points' => ['Private meeting links for VIP buyers and reseller teams', 'Banners with promos and order cut-off times', 'Show products up close with a phone camera', 'Your demos recorded on your computer, ready to post'],
            'plan' => $p['starter']['name'] . ' for small buyer groups',
            'img' => 'online-seller-team',
            'alt' => 'Two online sellers checking a sneaker order beside a laptop',
        ],
    ];
@endphp
<x-layouts.marketing
    title="Use Cases: Teams, Classes, Coaches & Podcasts · Meetly"
    description="How teams, teachers, coaches, freelancers, podcasters, churches, sellers and families holding online wakes in the Philippines use Meetly."
    :canonical="route('use-cases')"
    :schema="$schema">

    <x-marketing.page-hero crumb="Use cases" eyebrow="Use cases"
        title="One meeting app, <span class='text-gradient'>many kinds of rooms</span>"
        lead="From a {{ $p['free']['maxParticipants'] }}-person client call to a {{ $big }}-person prayer meeting, here is how people use Meetly's meetings, studio and recordings.">
        <x-slot:below>
            <nav aria-label="Use cases" class="mx-auto mt-10 flex max-w-4xl flex-wrap justify-center gap-2">
                @foreach ($cases as $case)
                    <a href="#{{ $case['id'] }}" class="inline-flex items-center gap-2 rounded-full bg-white px-4 py-2 text-sm font-semibold text-ink-700 shadow-soft ring-1 ring-ink-100 hover:text-brand-700 hover:ring-brand-200">
                        <x-dynamic-component :component="'lucide-' . $case['icon']" class="size-4 text-brand-600" /> {{ $case['eyebrow'] }}
                    </a>
                @endforeach
            </nav>
        </x-slot:below>
    </x-marketing.page-hero>

    @foreach ($cases as $i => $case)
        <section id="{{ $case['id'] }}" class="scroll-mt-24 py-14 sm:py-20 {{ $i % 2 === 1 ? 'bg-ink-50/70' : '' }}" aria-labelledby="{{ $case['id'] }}-title">
            <div class="container-page grid grid-cols-1 items-center gap-10 lg:grid-cols-2 lg:gap-16">
                <div class="{{ $i % 2 === 1 ? 'lg:order-2' : '' }}">
                    <div class="overflow-hidden rounded-3xl shadow-lift ring-1 ring-ink-100">
                        <x-marketing.photo :src="'images/marketing/' . $case['img'] . '.webp'" :alt="$case['alt']" :eager="$i === 0" class="aspect-[4/3] w-full" />
                    </div>
                </div>
                <div class="{{ $i % 2 === 1 ? 'lg:order-1' : '' }}">
                    <p class="eyebrow"><x-dynamic-component :component="'lucide-' . $case['icon']" class="size-3.5" /> {{ $case['eyebrow'] }}</p>
                    <h2 id="{{ $case['id'] }}-title" class="mt-4 text-3xl font-extrabold tracking-tight text-balance text-ink-900 sm:text-4xl">{{ $case['title'] }}</h2>
                    <p class="mt-4 text-lg leading-8 text-ink-600">{{ $case['text'] }}</p>
                    <ul class="mt-6 space-y-3">
                        @foreach ($case['points'] as $point)
                            <li class="flex gap-3 text-ink-700"><x-lucide-circle-check class="mt-0.5 size-5 shrink-0 text-emerald-600" /> {{ $point }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-6 inline-flex items-center gap-2 rounded-2xl bg-white px-4 py-3 text-sm text-ink-700 shadow-soft ring-1 ring-ink-100">
                        <x-lucide-badge-check class="size-5 shrink-0 text-brand-600" /> <span><strong class="text-ink-900">Good fit:</strong> {{ $case['plan'] }}</span>
                    </p>
                </div>
            </div>
        </section>
    @endforeach

    <section class="py-16 sm:py-20">
        <div class="container-page">
            <div class="grid grid-cols-1 gap-5 md:grid-cols-3">
                <a href="{{ route('features') }}" class="group rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 hover:ring-brand-200">
                    <x-lucide-layers class="size-7 text-brand-600" />
                    <h2 class="mt-4 text-lg font-extrabold text-ink-900">All features</h2>
                    <p class="mt-1.5 text-sm leading-6 text-ink-600">Meetings, webinars, recording, join forms and booking pages.</p>
                    <span class="mt-4 inline-flex items-center gap-1 text-sm font-bold text-brand-700">Explore <x-lucide-arrow-right class="size-4 transition group-hover:translate-x-0.5" /></span>
                </a>
                <a href="{{ route('studio') }}" class="group rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 hover:ring-brand-200">
                    <x-lucide-wand-sparkles class="size-7 text-brand-600" />
                    <h2 class="mt-4 text-lg font-extrabold text-ink-900">Live Studio</h2>
                    <p class="mt-1.5 text-sm leading-6 text-ink-600">Layouts, lower thirds, music and occasion packs.</p>
                    <span class="mt-4 inline-flex items-center gap-1 text-sm font-bold text-brand-700">Take the tour <x-lucide-arrow-right class="size-4 transition group-hover:translate-x-0.5" /></span>
                </a>
                <a href="{{ route('pricing') }}" class="group rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 hover:ring-brand-200">
                    <x-lucide-calculator class="size-7 text-brand-600" />
                    <h2 class="mt-4 text-lg font-extrabold text-ink-900">Find your plan</h2>
                    <p class="mt-1.5 text-sm leading-6 text-ink-600">Use the calculator to see what your meetings will cost.</p>
                    <span class="mt-4 inline-flex items-center gap-1 text-sm font-bold text-brand-700">See pricing <x-lucide-arrow-right class="size-4 transition group-hover:translate-x-0.5" /></span>
                </a>
            </div>
        </div>
    </section>

    <x-marketing.cta />
</x-layouts.marketing>
