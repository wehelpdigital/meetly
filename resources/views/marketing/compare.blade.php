@use('App\Support\Plans')
@use('App\Support\Credits')
@php
    $free = $plans['free'];
    $starter = $plans['starter'];
    $freeSize = (int) $pricing['freePeople'];
    $maxPeople = (int) $pricing['maxPeople'];
    $lowestCredit = Plans::money(min(array_column(Credits::tierTable(), 'price')));
    $columns = ['meetly' => 'Meetly', 'zoom' => 'Zoom Workplace', 'meet' => 'Google Meet', 'teams' => 'Microsoft Teams', 'messenger' => 'Messenger'];
    $rows = [
        [
            'label' => 'Free plan',
            'meetly' => 'Up to ' . $free['maxParticipants'] . ' people, ' . Plans::minutesLabel($free['maxMeetingMinutes']) . ' per meeting',
            'zoom' => 'Basic: up to 100 participants, 40 min per meeting',
            'meet' => 'Up to 100 participants; 60 min when 3+ people join (1:1 calls up to 24 h)',
            'teams' => 'Teams (free): up to 100 participants for 60 min; for personal use',
            'messenger' => 'Free group video calls; limits not published',
        ],
        [
            'label' => 'Entry paid plan (list price)',
            'meetly' => '<strong>' . $starter['name'] . ': ' . Plans::money($starter['price']) . '/month</strong> or ' . Plans::money($starter['yearlyPrice']) . '/year, priced in pesos',
            'zoom' => 'Pro: US$16.99/user/month billed monthly, or US$14.16 billed yearly',
            'meet' => 'Business Starter: US$7/user/month with a 1-year commitment',
            'teams' => 'Teams Essentials: US$4.00/user/month, paid yearly',
            'messenger' => 'No paid plan',
        ],
        [
            'label' => 'People per meeting on that plan',
            'meetly' => $starter['maxParticipants'] . ', unlimited use; <strong>up to ' . $maxPeople . ' with credits</strong>',
            'zoom' => '100',
            'meet' => '100',
            'teams' => '300',
            'messenger' => 'Not published',
        ],
        [
            'label' => 'Longest meeting on that plan',
            'meetly' => Plans::minutesLabel($starter['maxMeetingMinutes']),
            'zoom' => '30 hours',
            'meet' => '24 hours',
            'teams' => '30 hours',
            'messenger' => 'Not published',
        ],
        [
            'label' => 'Webinars',
            'meetly' => '<strong>Included</strong>: stage, audience chat and raised hands. Free up to ' . $freeSize . ' people on ' . $starter['name'] . '; bigger webinars use credits, from ' . $lowestCredit . ' per person-hour',
            'zoom' => 'Separate Zoom Webinars plan, from US$89/month billed monthly (US$66.67 billed yearly)',
            'meet' => 'No webinar plan documented; live streaming on Enterprise editions',
            'teams' => 'Teams webinars and town halls with Teams Enterprise: up to 1,000 interactive attendees',
            'messenger' => 'Not documented',
        ],
        [
            'label' => 'Built-in studio',
            'meetly' => '<strong>Replaces OBS</strong>: scenes with cut or fade, cameras, screens and images placed anywhere, layers, audio mixer, branding kit. Recorded as you see it',
            'zoom' => 'Zoom Webinars Plus adds a private backstage, layouts and scenes; webinars can stream out over RTMP',
            'meet' => 'Not documented',
            'teams' => 'Meeting themes with Teams Premium; events can take an external encoder over RTMP-In or SRT-In',
            'messenger' => 'Not documented',
        ],
        [
            'label' => 'Recording',
            'meetly' => '<strong>Every plan</strong>, in the browser, with studio effects (' . Plans::storageLabel($free['storageMb']) . ' on Free, ' . Plans::storageLabel($starter['storageMb']) . ' on ' . $starter['name'] . ', more with credits)',
            'zoom' => 'Basic: local only. Pro: local + 10 GB cloud',
            'meet' => 'Business Standard and up',
            'teams' => 'Teams Essentials includes recordings and transcripts',
            'messenger' => 'Not documented',
        ],
        [
            'label' => 'Built-in video editor',
            'meetly' => '<strong>Yes</strong>: split, move, trim, cut, blur faces or screens, mute parts',
            'zoom' => 'Trim cloud recordings',
            'meet' => 'Not documented',
            'teams' => 'Edit in Clipchamp, when your Microsoft 365 plan includes it (e.g. Business Standard or Premium)',
            'messenger' => 'Not documented',
        ],
        [
            'label' => 'Effects during the call',
            'meetly' => '<strong>Live Studio</strong>: backgrounds and blur, lower thirds, banners, frames, soundboard, music, falling effects, occasion packs',
            'zoom' => 'Virtual backgrounds, filters, Immersive View, avatars',
            'meet' => 'Backgrounds, blur, filters; studio lighting on some editions',
            'teams' => 'Background blur and background images',
            'messenger' => 'AI backgrounds, noise suppression',
        ],
        [
            'label' => 'Whiteboard',
            'meetly' => '<strong>Every plan</strong>: draw and highlight together on the stage, and save the board as a picture',
            'zoom' => 'Basic and Pro: Whiteboard Basic with 3 editable boards; unlimited boards are a US$7/month add-on or come with Business',
            'meet' => 'No built-in board since Jamboard closed at the end of 2024; add-ons such as FigJam, Lucidspark or Miro',
            'teams' => 'Microsoft Whiteboard in meetings with business licences; not in Teams (free)',
            'messenger' => 'Not documented',
        ],
        [
            'label' => 'File sharing in the meeting',
            'meetly' => '<strong>Every plan</strong>: files of up to 25 MB in the chat, kept with the meeting so you can download or delete them later',
            'zoom' => 'File transfer in the meeting chat, when the account admin allows it',
            'meet' => 'Business Starter and up, for meetings scheduled in Calendar (Google Chat files up to 200 MB)',
            'teams' => 'Files in chat; up to 100 MB per file on paid plans',
            'messenger' => 'Files of up to 100 MB in chats',
        ],
        [
            'label' => 'Your brand on join pages',
            'meetly' => '<strong>' . $starter['name'] . '</strong>: your logo and colours on the join screen, the sign-up form, booking pages and guest e-mails, and your logo or icon on the goodbye screen',
            'zoom' => 'Pro: a banner and logo on meeting registration pages and e-mails; more account branding on Business and up',
            'meet' => 'No built-in branding; Google points to its partner Brandlive (a separate licence) for branded events',
            'teams' => 'Webinar sign-up pages take a banner, logo and colour; branded meeting themes need Teams Premium',
            'messenger' => 'No',
        ],
        [
            'label' => 'Sign-up forms & reminders',
            'meetly' => '<strong>' . $starter['name'] . '</strong>: your own questions, optional phone, reminder e-mails from a week to 15 minutes before, and your own thank-you link',
            'zoom' => 'Pro: meeting registration with custom questions; automatic reminder e-mails are documented for Zoom Webinars',
            'meet' => 'No built-in registration; Google points to Brandlive',
            'teams' => 'Teams Essentials: event registration with custom questions; choosing reminder times needs an Enterprise-tier licence',
            'messenger' => 'No',
        ],
        [
            'label' => 'Who joined, with export',
            'meetly' => '<strong>' . $starter['name'] . '</strong>: everyone who registered and everyone who came in, with join and leave times, as CSV',
            'zoom' => 'Pro: participant reports, exported as CSV',
            'meet' => 'Business Plus and up: an attendance report sent as a Google Sheet',
            'teams' => 'Teams Essentials: organisers download the attendance report as CSV',
            'messenger' => 'No',
        ],
        [
            'label' => 'Send joiners to another app',
            'meetly' => '<strong>' . $starter['name'] . '</strong>: paste a webhook URL on a meeting or booking page; signed JSON for each sign-up and each person who joins, no developer account',
            'zoom' => 'Marketplace webhooks for registrations and participants joining; you build an app with your own HTTPS endpoint',
            'meet' => 'Workspace Events API for people joining and leaving, through a Google Cloud project and Pub/Sub; no registration events',
            'teams' => 'Microsoft Graph change notifications; needs an Entra app with admin consent and your own HTTPS endpoint',
            'messenger' => 'No',
        ],
        [
            'label' => 'Booking pages',
            'meetly' => '<strong>' . $starter['name'] . '</strong>: each booking creates the meeting; visitors pick in their own time zone and you see it in Philippine time; e-mail reminders for both',
            'zoom' => 'Basic: one booking page with Zoom Scheduler; the full Scheduler is US$5.99/user/month (US$4.99 billed yearly), included in Business',
            'meet' => 'Google Calendar: one booking page on free and Business Starter; reminders and more pages from Business Standard',
            'teams' => 'Teams Essentials includes Microsoft Bookings, which adds Teams meeting links',
            'messenger' => 'No',
        ],
        [
            'label' => 'Transcripts & AI',
            'meetly' => 'AI transcripts on every plan (' . $free['transcriptionMinutes'] . ' min/month on Free); <strong>AI highlight clips</strong> on ' . $starter['name'],
            'zoom' => '3 AI summaries a month on Basic; transcripts and unlimited AI summaries on Pro',
            'meet' => 'Transcripts and Gemini notes from Business Standard',
            'teams' => 'Intelligent recap needs a Teams Premium or Copilot licence',
            'messenger' => 'Not documented',
        ],
        [
            'label' => 'Paying from the Philippines',
            'meetly' => '<strong>Prices in ₱; GCash or PayPal</strong>; no auto-renewal',
            'zoom' => 'GCash is a listed payment method in the Philippines',
            'meet' => 'Card payments; GCash not listed',
            'teams' => 'Credit or debit card; other methods vary by country',
            'messenger' => 'Free, nothing to pay',
        ],
    ];
    $sources = [
        ['Zoom pricing', 'https://zoom.us/pricing'],
        ['Zoom Webinars pricing', 'https://zoom.us/pricing/events'],
        ['Zoom Webinars features', 'https://www.zoom.com/en/products/webinars/'],
        ['Zoom: backgrounds and filters', 'https://www.zoom.com/en/products/virtual-meetings/features/backgrounds-filters/'],
        ['Zoom: supported payment methods (GCash)', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0061567'],
        ['Zoom: trimming cloud recordings', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0064204'],
        ['Google Workspace pricing (Philippines)', 'https://workspace.google.com/intl/en_ph/pricing'],
        ['Google Meet: free meeting limits', 'https://support.google.com/meet/answer/7317473'],
        ['Google Meet features by Workspace edition', 'https://knowledge.workspace.google.com/admin/meet/compare-meet-features-across-google-workspace-editions'],
        ['Google Meet: backgrounds and effects', 'https://support.google.com/meet/answer/10058482'],
        ['Google: payment options by country', 'https://knowledge.workspace.google.com/admin/billing/payment-options-in-my-country'],
        ['Microsoft Teams Essentials', 'https://www.microsoft.com/en-us/microsoft-teams/essentials'],
        ['Microsoft Teams (free): meetings', 'https://support.microsoft.com/en-US/teams/free/meetings/create-a-meeting-in-microsoft-teams-free'],
        ['Microsoft Teams: plan meetings, webinars and town halls', 'https://learn.microsoft.com/en-us/microsoftteams/plan-events'],
        ['Microsoft Clipchamp for work accounts', 'https://support.microsoft.com/en-gb/clipchamp/how-to-access-microsoft-clipchamp-with-your-work-or-school-account'],
        ['Microsoft 365: payment methods', 'https://learn.microsoft.com/en-us/microsoft-365/commerce/billing-and-payments/manage-payment-methods'],
        ['Messenger Help: video calls', 'https://www.messenger.com/help/messenger-app/1414800065460231'],
        ['Meta: Messenger Rooms update', 'https://about.fb.com/news/2020/04/privacy-matters-messenger-rooms/'],
        ['Meta: AI backgrounds in Messenger calls', 'https://about.fb.com/news/2024/11/introducing-ai-backgrounds-noise-suppression-and-more-messenger-calling/'],
        ['Zoom: meeting registration and branding', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0065026'],
        ['Zoom Webinars: reminder e-mails', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0065074'],
        ['Zoom: meeting reports', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0073594'],
        ['Zoom: webhooks', 'https://developers.zoom.us/docs/api/webhooks/'],
        ['Zoom Scheduler pricing', 'https://zoom.us/pricing/scheduler'],
        ['Zoom Whiteboard pricing', 'https://zoom.us/pricing/whiteboard'],
        ['Zoom: sending files in meeting chat', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0058822'],
        ['Google Meet and Brandlive', 'https://workspace.google.com/blog/product-announcements/google-meet-partners-brandlive-broadens-support-large-scale-online-events-and-webinars'],
        ['Google Meet: attendance reports', 'https://support.google.com/meet/answer/10090454'],
        ['Google Workspace Events API for Meet', 'https://developers.google.com/workspace/events/guides/events-meet'],
        ['Google Calendar: appointment schedules', 'https://support.google.com/calendar/answer/16287038'],
        ['Google Workspace: the next phase of whiteboarding', 'https://workspaceupdates.googleblog.com/2023/09/the-next-phase-of-digital-whiteboarding-for-google-workspace.html'],
        ['Google Meet: chat continues in Google Chat', 'https://workspaceupdates.googleblog.com/2025/11/continue-conversations-google-chat-google-meet.html'],
        ['Google Chat: file limits', 'https://support.google.com/chat/answer/7651457'],
        ['Microsoft Teams: customise a webinar', 'https://support.microsoft.com/office/customize-a-webinar-in-microsoft-teams-20491c28-863f-479b-8f61-85046d124f10'],
        ['Microsoft Teams: meetings and events features', 'https://learn.microsoft.com/en-us/microsoftteams/meetings-events-feature-comparison'],
        ['Microsoft Teams: events licensing', 'https://learn.microsoft.com/en-us/microsoftteams/events-licensing'],
        ['Microsoft Teams: attendance reports', 'https://support.microsoft.com/teams/meetings/manage-meeting-attendance-reports-in-microsoft-teams'],
        ['Microsoft Graph: online meeting notifications', 'https://learn.microsoft.com/en-us/graph/changenotifications-for-onlinemeeting'],
        ['Microsoft Bookings overview', 'https://learn.microsoft.com/en-us/microsoft-365/bookings/bookings-overview'],
        ['Microsoft Teams (free): subscriptions', 'https://support.microsoft.com/en-US/teams/free/get-started/learn-more-about-subscriptions-for-microsoft-teams-free'],
        ['Microsoft Teams: limits and specifications', 'https://learn.microsoft.com/en-us/microsoftteams/limits-specifications-teams'],
        ['Meta: files in Messenger chats', 'https://about.fb.com/news/2024/04/hd-photos-shared-albums-and-more-on-messenger/'],
        ['Messenger features', 'https://www.messenger.com/features'],
    ];
@endphp
<x-layouts.marketing
    title="Meetly vs Zoom, Google Meet, Teams & Messenger"
    description="A fair comparison of Meetly with Zoom, Google Meet, Teams and Messenger: prices, webinars, recording, a studio, whiteboard, branding and booking pages."
    :canonical="route('compare')"
    :schema="$schema">

    <x-marketing.page-hero crumb="Compare" eyebrow="Compare"
        title="Meetly vs Zoom, Google Meet, Teams and Messenger"
        lead="Looking for a cheap Zoom alternative in the Philippines? Here is an honest side-by-side: where Meetly is ahead, and where the big names are stronger.">
        <a href="#table" class="btn btn-lg btn-primary">See the comparison <x-lucide-arrow-down class="size-5" /></a>
        <a href="{{ route('pricing') }}" class="btn btn-lg btn-light">Meetly pricing</a>
    </x-marketing.page-hero>

    {{-- Where Meetly wins --}}
    <section class="pb-8" aria-labelledby="wins-title">
        <div class="container-page">
            <h2 id="wins-title" class="sr-only">Where Meetly is ahead</h2>
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['coins', 'Priced in pesos', Plans::money($starter['price']) . ' a month for meetings of up to ' . $starter['maxParticipants'] . ' people, and pay-as-you-go credits for webinars of up to ' . $maxPeople . '.'],
                    ['wallet', 'GCash & PayPal', 'Pay for a month or a year. Nothing renews by itself, so there are no surprise charges.'],
                    ['wand-sparkles', 'Studio, editor & AI built in', 'Scenes, layers and an audio mixer live, so you can drop OBS. Then cut, blur and mute, and let AI find the clips for reels.'],
                    ['calendar-check', 'Your brand, forms & bookings', 'Your logo on join pages, sign-up forms with reminders, attendance export, webhooks and booking pages, all in ' . $starter['name'] . '.'],
                ] as [$icon, $title, $text])
                    <div class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
                        <span class="grid size-11 place-items-center rounded-2xl bg-brand-600 text-white shadow-glow"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
                        <h3 class="mt-4 font-extrabold text-ink-900">{{ $title }}</h3>
                        <p class="mt-1.5 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Table --}}
    <section id="table" class="py-16 sm:py-20" aria-labelledby="table-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Side by side" id="table-title" title="How the plans compare"
                lead="Free plans, the cheapest paid plan of each, webinars, studio and collaboration tools, sign-ups and bookings, as published by each company. Competitor prices are their list prices in US dollars, per user." />
            <p class="mt-6 text-center text-xs font-semibold text-ink-500 md:hidden">Swipe the table sideways to see every app <x-lucide-arrow-right class="inline size-3.5" /></p>
            <div class="mt-6 overflow-x-auto rounded-3xl bg-white shadow-soft ring-1 ring-ink-100 md:mt-12">
                <table class="w-full min-w-[66rem] text-left text-sm">
                    <caption class="sr-only">Meetly compared with Zoom Workplace, Google Meet, Microsoft Teams and Messenger</caption>
                    <thead>
                        <tr class="border-b border-ink-100">
                            <th scope="col" class="sticky left-0 z-10 w-32 bg-white px-4 py-5 text-xs font-bold tracking-wide text-ink-500 uppercase sm:w-44 sm:px-5">What we compared</th>
                            @foreach ($columns as $key => $name)
                                <th scope="col" class="min-w-[12rem] px-5 py-5 {{ $key === 'meetly' ? 'bg-brand-600 text-white' : 'text-ink-900' }}">
                                    <span class="flex items-center gap-2 text-base font-extrabold">@if ($key === 'meetly')<x-brand.mark size="size-6" />@endif {{ $name }}</span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ink-100">
                        @foreach ($rows as $row)
                            <tr class="align-top">
                                <th scope="row" class="sticky left-0 z-10 bg-white px-4 py-4 font-bold text-ink-900 shadow-[1px_0_0_rgb(15_16_36/0.06)] sm:px-5">{{ $row['label'] }}</th>
                                @foreach ($columns as $key => $name)
                                    <td class="px-5 py-4 leading-6 {{ $key === 'meetly' ? 'bg-brand-50 text-ink-800 [&_strong]:text-brand-800' : 'text-ink-600' }}">{!! $row[$key] !!}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-4 text-xs leading-5 text-ink-500">
                List prices as checked in December 2026; competitors may change them. Every competitor fact comes from the company's own pages, checked on 8 December 2026. Zoom, Google and Microsoft prices are the US-dollar list prices shown on their own pages (Google's Philippine page also shows US dollars), before tax.
                Messenger Rooms was discontinued in 2023, so we compare Messenger's group video calls. "Not documented" means we could not find it in the company's own help pages. <a href="#sources" class="font-semibold text-brand-700 hover:underline">Sources</a>
            </p>
        </div>
    </section>

    {{-- Fair play --}}
    <section class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="fair-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Being fair" id="fair-title"
                title="Where the others are stronger"
                lead="We would rather you pick the right tool than the wrong one. Here is where Zoom, Meet, Teams and Messenger beat Meetly today." />
            <div class="mt-12 grid grid-cols-1 gap-5 md:grid-cols-2">
                @foreach ([
                    ['Zoom Workplace', 'Much bigger meetings (300 on Business, up to 1,000 with the Large Meetings add-on), webinars, phone dial-in, breakout rooms, whiteboards and desktop apps.'],
                    ['Google Meet', 'Part of Google Workspace, with Gmail, Calendar and Drive in one account. Enterprise plans go up to 1,000 participants and add live streaming.'],
                    ['Microsoft Teams', 'Lives inside Microsoft 365 with Office files, chat channels and admin tools. Teams Essentials allows 300 participants for up to 30 hours.'],
                    ['Messenger', 'Free, and nearly everyone already has it. For a quick call with family or friends, it is hard to beat.'],
                ] as [$name, $text])
                    <div class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100 sm:p-7">
                        <h3 class="text-lg font-extrabold text-ink-900">{{ $name }}</h3>
                        <p class="mt-2 leading-7 text-ink-600">{{ $text }}</p>
                    </div>
                @endforeach
            </div>
            <div class="mt-5 rounded-3xl bg-ink-950 p-6 text-white sm:p-8">
                <h3 class="text-lg font-extrabold">And Meetly's own limits</h3>
                <p class="mt-2 leading-7 text-ink-300">Meetly is a new product. It runs in the browser rather than as a desktop app, and meetings and webinars top out at {{ $maxPeople }} people, using credits above {{ $freeSize }}. If you need town halls of 1,000 or a dial-in phone number, one of the tools above is the better choice. If you meet in groups of up to {{ $maxPeople }} and want great-looking recordings for less, try Meetly.</p>
            </div>
        </div>
    </section>

    <x-marketing.faq :items="$faqs" title="Comparison questions" />

    {{-- Sources --}}
    <section id="sources" class="pb-16" aria-labelledby="sources-title">
        <div class="container-page">
            <div class="rounded-3xl bg-ink-50 p-6 ring-1 ring-ink-100 sm:p-8">
                <h2 id="sources-title" class="text-base font-extrabold text-ink-900">Sources</h2>
                <p class="mt-1 text-xs text-ink-500">Checked on 8 December 2026. Product names and trademarks belong to their owners; Meetly is not affiliated with them.</p>
                <ul class="mt-4 grid grid-cols-1 gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
                    @foreach ($sources as [$label, $url])
                        <li><a href="{{ $url }}" rel="nofollow noopener" target="_blank" class="inline-flex items-start gap-1.5 text-ink-600 hover:text-brand-700"><x-lucide-external-link class="mt-0.5 size-3.5 shrink-0" /> {{ $label }}</a></li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    <x-marketing.cta title="Try the Zoom alternative made for the Philippines." />
</x-layouts.marketing>
