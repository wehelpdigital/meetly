@use('App\Services\Meet\WebinarStage')
@use('App\Support\Currency')
@use('App\Support\Plans')
@use('App\Support\WebinarTime')
@php
    $free = $plans['free'];
    $starter = $plans['starter'];
    $maxWebinar = $webinar['maxPeople'];
    $offer = WebinarTime::offer();
    $onFree = Plans::peopleLabel($free['maxParticipants']) . ', ' . lcfirst(Plans::monthlyLabel($free['monthlyMinutes']));
    $onStarter = '<strong>' . $starter['name'] . '</strong> (' . Currency::price($starter) . '/month)';
    $teamSeats = (int) \App\Support\TeamPack::pricing()['seats'];
    $columns = ['meetly' => 'LemonJuice', 'zoom' => 'Zoom Workplace', 'meet' => 'Google Meet', 'teams' => 'Microsoft Teams'];

    /*
     * Plans and prices: plain facts, as each company lists them.
     */
    $planRows = [
        [
            'label' => 'Free plan',
            'meetly' => $onFree . ', no cut-off in the middle of a call. <strong>Studio, recording, webinars, the video editor, join forms and booking pages included</strong>; a small LemonJuice mark on meetings and recordings',
            'zoom' => 'Basic: up to 100 participants, 40 min per meeting',
            'meet' => 'Up to 100 participants; 60 min when 3+ people join (1:1 calls up to 24 h)',
            'teams' => 'Teams (free): up to 100 participants for 60 min; for personal use',
        ],
        [
            'label' => 'Entry paid plan (list price)',
            'meetly' => '<strong>' . $starter['name'] . ': ' . Currency::price($starter) . '/month</strong> or ' . Currency::price($starter, 'yearlyPrice') . '/year' . (Currency::usd() ? '' : ', priced in pesos') . ', for everything below',
            'zoom' => 'Pro: US$16.99/user/month billed monthly, or US$14.16 billed yearly',
            'meet' => 'Business Starter: US$7/user/month with a 1-year commitment',
            'teams' => 'Teams Essentials: US$4.00/user/month, paid yearly',
        ],
        [
            'label' => 'People per meeting on that plan',
            'meetly' => $starter['maxParticipants'] . ', unlimited meetings; <strong>up to ' . $maxWebinar . ' in a webinar</strong> with webinar time',
            'zoom' => '100',
            'meet' => '100',
            'teams' => '300',
        ],
        [
            'label' => 'Longest meeting on that plan',
            'meetly' => Plans::minutesLabel($starter['maxMeetingMinutes']) . '; a webinar up to ' . Plans::minutesLabel($webinar['maxSessionMinutes']),
            'zoom' => '30 hours',
            'meet' => '24 hours',
            'teams' => '30 hours',
        ],
    ];

    /*
     * Feature by feature. Each cell is [status, text]:
     *   yes   included on the plan compared above
     *   paid  only on a pricier plan or as a paid add-on
     *   app   a separate app
     *   dev   only by building an app with their developer tools
     *   part  part of it
     *   no    not available, or not in the company's own help pages
     */
    $featureRows = [
        [
            'label' => 'Built-in studio',
            'meetly' => ['yes', '<strong>Every plan</strong>: replaces OBS. Scenes with cut, fade or a bumper, cameras, screens and images placed anywhere, layers, audio mixer, branding kit. Recorded as you see it'],
            'zoom' => ['paid', 'Zoom Webinars Plus (from US$99/month) adds a backstage, layouts and scenes, for webinars only'],
            'meet' => ['no', 'Not documented'],
            'teams' => ['part', 'Meeting themes need a higher licence; events can take an external encoder over RTMP-In or SRT-In'],
        ],
        [
            'label' => 'Bumper videos between scenes',
            'meetly' => ['yes', '<strong>Every plan</strong>: a short video plays as you switch scenes, in the meeting, the recording and the live stream'],
            'zoom' => ['paid', 'Scene transitions in Production Studio, with Zoom Webinars Plus; not in meetings'],
            'meet' => ['no', 'Not documented'],
            'teams' => ['no', 'Not documented'],
        ],
        [
            'label' => 'Go live on Facebook, YouTube & TikTok',
            'meetly' => ['yes', $onStarter . ': Facebook Pages, YouTube channels, TikTok and custom RTMP, more than one at a time, with studio effects'],
            'zoom' => ['yes', 'Pro: Facebook, YouTube, Twitch and custom RTMP, up to 3 at once; TikTok not named'],
            'meet' => ['paid', 'YouTube only, from a computer, on Enterprise Starter and up or Workspace Individual'],
            'teams' => ['part', 'RTMP-Out through a streaming app, one stream at a time, once an admin turns it on'],
        ],
        [
            'label' => 'Viewer comments on screen',
            'meetly' => ['yes', $onStarter . ': Facebook and YouTube comments come into the meeting; put one on screen with a look and an animation, keep banned words off'],
            'zoom' => ['part', 'Pro: read and answer YouTube, Facebook and Twitch chat in the Live Streaming app; showing comments on screen is not documented'],
            'meet' => ['no', 'Not documented'],
            'teams' => ['no', 'Not documented; comments stay on the streaming site'],
        ],
        [
            'label' => 'Sell on screen',
            'meetly' => ['yes', $onStarter . ': a product with a Buy now button on the stage, sale countdown and stock, comment codes that send the link, and click reports'],
            'zoom' => ['paid', 'Zoom Webinars Plus (from US$99/month): link cards with a click report, in webinars only; no comment codes'],
            'meet' => ['no', 'Not documented'],
            'teams' => ['no', 'Not documented'],
        ],
        [
            'label' => 'Video editor',
            'meetly' => ['yes', '<strong>Every plan</strong>: timeline, cuts, titles, music, layers, voice-over, auto cut into parts; save to your computer, YouTube, Drive or Dropbox'],
            'zoom' => ['part', 'Trim only; a timeline editor (Content Studio) is in limited preview for Webinars Plus and Events customers'],
            'meet' => ['app', 'Google Vids, a separate app; Meet recording needs Business Standard (US$14/user/month)'],
            'teams' => ['app', 'Clipchamp, a separate app, with Microsoft 365 Business Standard (US$14/user/month)'],
        ],
        [
            'label' => 'AI clips for Reels, Shorts & TikTok',
            'meetly' => ['yes', $onStarter . ': the AI picks the best moments as tall, square or wide clips, with titles and captions; ' . number_format($starter['transcriptionMinutes']) . ' minutes of video a month'],
            'zoom' => ['paid', 'Content Studio makes AI clips in a limited preview, for Webinars Plus and Events; not in Workplace plans'],
            'meet' => ['no', 'Video recaps sum up a meeting; they are not clips for social media'],
            'teams' => ['app', 'Clipchamp (separate app) can draft one video from your footage, tall too'],
        ],
        [
            'label' => 'Make a video smaller',
            'meetly' => ['yes', '<strong>Every plan</strong>: Smallest, Balanced, or the size it must fit under, as MP4, WebM, MOV or MKV, right in your browser; in the video editor too'],
            'zoom' => ['no', 'Not documented'],
            'meet' => ['no', 'Not documented'],
            'teams' => ['app', 'Clipchamp, a separate app: export at 480p, 720p, 1080p or 4K, with no size to aim for'],
        ],
        [
            'label' => 'Sound editor with recording',
            'meetly' => ['yes', '<strong>Every plan</strong>: record, cut, fade, clean up noise and add effects on many tracks, then play the sounds in meetings and videos'],
            'zoom' => ['no', 'Not documented'],
            'meet' => ['no', 'Not documented'],
            'teams' => ['app', 'Clipchamp, a separate app: a voice recorder and noise suppression inside a video project'],
        ],
        [
            'label' => 'Slides made in the app',
            'meetly' => ['yes', '<strong>Every plan</strong>: 200 layouts, 200 templates and 33 transitions; shown on the stage, and a layer in the video editor'],
            'zoom' => ['yes', 'Zoom Slides: editing on every plan, shown in meetings; its AI features cost US$10/user/month'],
            'meet' => ['app', 'Google Slides, a separate app; slide controls in Meet need Business Standard (US$14/user/month)'],
            'teams' => ['app', 'PowerPoint Live shows PowerPoint files, a separate app'],
        ],
        [
            'label' => 'Polls & quizzes with a leaderboard',
            'meetly' => ['yes', '<strong>Every plan</strong>: polls and quizzes with the right answer, results on the stage and a leaderboard'],
            'zoom' => ['part', 'Pro: polls and quizzes; a leaderboard needs a third-party Marketplace app'],
            'meet' => ['paid', 'Polls only, from Business Standard (US$14/user/month); no quizzes'],
            'teams' => ['part', 'Forms polls can be quizzes; no scores or leaderboard'],
        ],
        [
            'label' => 'Questions put on screen',
            'meetly' => ['yes', '<strong>Every plan</strong>: guests send questions and the host picks which one shows on the stage'],
            'zoom' => ['no', 'Q&A, but showing a question on screen is not documented'],
            'meet' => ['no', 'Q&A from Business Standard; questions can be hidden or marked answered, not shown on screen'],
            'teams' => ['no', 'Q&A with approval; showing on screen is not documented'],
        ],
        [
            'label' => 'Your brand on join pages',
            'meetly' => ['yes', '<strong>Every plan</strong>: your logo and colours on the join screen, the sign-up form, booking pages and guest e-mails, and your logo or icon on the goodbye screen'],
            'zoom' => ['yes', 'Pro: a banner and logo on meeting registration pages and e-mails'],
            'meet' => ['no', 'No built-in branding; Google points to its partner Brandlive (a separate licence)'],
            'teams' => ['part', 'Webinar sign-up pages take a banner, logo and colour; branded meeting themes need a higher licence'],
        ],
        [
            'label' => 'Sign-up forms & reminders',
            'meetly' => ['yes', '<strong>Every plan</strong>: your own questions, optional phone, reminder e-mails from a week to 15 minutes before, and your own thank-you link'],
            'zoom' => ['yes', 'Pro: meeting registration with custom questions; automatic reminders are documented for Zoom Webinars'],
            'meet' => ['no', 'No built-in registration; Google points to Brandlive'],
            'teams' => ['yes', 'Teams Essentials: event registration with custom questions; choosing reminder times needs Teams Enterprise'],
        ],
        [
            'label' => 'Who joined, with export',
            'meetly' => ['yes', '<strong>Every plan</strong>: everyone who registered and everyone who came in, with join and leave times, as CSV'],
            'zoom' => ['yes', 'Pro: participant reports, exported as CSV'],
            'meet' => ['paid', 'Business Plus and up: an attendance report sent as a Google Sheet'],
            'teams' => ['yes', 'Teams Essentials: organisers download the attendance report as CSV'],
        ],
        [
            'label' => 'Contacts saved from sign-ups (CRM)',
            'meetly' => ['yes', '<strong>Every plan</strong>: everyone who signs up, books or joins with an e-mail, with their form answers as fields and a tag for each meeting, by themselves'],
            'zoom' => ['app', 'No contact list of its own; CRM apps from the Zoom App Marketplace'],
            'meet' => ['no', 'Not documented'],
            'teams' => ['no', 'Not built in; Dynamics 365 is a separate product'],
        ],
        [
            'label' => 'Each person’s history across meetings',
            'meetly' => ['yes', '<strong>Every plan</strong>: one timeline per person: when they signed up, joined and left, what they clicked, the codes they typed, their poll answers and questions'],
            'zoom' => ['part', 'Pro: participant reports list join and leave times, one meeting at a time'],
            'meet' => ['paid', 'Business Plus and up: an attendance report with join and leave times, one meeting at a time'],
            'teams' => ['part', 'An attendance and engagement report for each meeting or event, with join and leave times'],
        ],
        [
            'label' => 'Customer analytics',
            'meetly' => ['yes', $onStarter . ': an engagement score for each person, the funnel from signing up to buying, who keeps coming back, and your best meetings'],
            'zoom' => ['paid', 'Engagement analytics come with Zoom Webinars and Events, a separate plan from US$89/month'],
            'meet' => ['no', 'Not documented beyond attendance reports'],
            'teams' => ['paid', 'Town hall insights are an advanced town hall feature (Teams Enterprise)'],
        ],
        [
            'label' => 'Certificates of attendance',
            'meetly' => ['yes', '<strong>Every plan</strong>: sent by themselves after each session, 12 designs, 13 paper sizes, your own rule'],
            'zoom' => ['paid', 'Zoom Webinars Plus and Events (from US$99/month) only; not in meetings'],
            'meet' => ['no', 'Not documented'],
            'teams' => ['no', 'Not documented'],
        ],
        [
            'label' => 'Send joiners to another app',
            'meetly' => ['yes', '<strong>Every plan</strong>: paste a webhook URL on a meeting or booking page; signed JSON for each sign-up and each person who joins, no developer account'],
            'zoom' => ['dev', 'Marketplace webhooks: you build an app with your own HTTPS endpoint'],
            'meet' => ['dev', 'Workspace Events API through a Google Cloud project and Pub/Sub; no registration events'],
            'teams' => ['dev', 'Microsoft Graph change notifications; needs an Entra app with admin consent'],
        ],
        [
            'label' => 'Booking pages',
            'meetly' => ['yes', '<strong>Every plan</strong>: each booking creates the meeting; visitors pick in their own time zone and you see it in Philippine time; reminders for both' . (\App\Services\Calendar\CalendarLinks::app() ? '. Connect Google Calendar to skip your busy times and add each booking to it' : '')],
            'zoom' => ['paid', 'One booking page on Basic; the full Zoom Scheduler is US$5.99/user/month'],
            'meet' => ['part', 'One booking page on free and Business Starter; reminders and more pages from Business Standard'],
            'teams' => ['yes', 'Teams Essentials includes Microsoft Bookings'],
        ],
        [
            'label' => 'Webinars',
            'meetly' => ['yes', '<strong>Every plan, no monthly fee</strong>: stage, audience chat and raised hands. Webinar time is ' . $offer . ' for up to ' . $maxWebinar . ' people'],
            'zoom' => ['paid', 'A separate Zoom Webinars plan, from US$89/month billed monthly (US$66.67 billed yearly)'],
            'meet' => ['no', 'No webinar plan documented'],
            'teams' => ['paid', 'Webinars and town halls with Teams Enterprise: up to 1,000 interactive attendees'],
        ],
        [
            'label' => 'Pre-recorded webinars',
            'meetly' => ['yes', $onStarter . ': a video plays by itself for everyone at a set time, with the chat open and products shown on cue'],
            'zoom' => ['paid', 'Simulive on Zoom Webinars Plus (from US$99/month), Sessions and Events'],
            'meet' => ['no', 'Not documented'],
            'teams' => ['no', 'Not documented; pre-recorded video only through an RTMP-In encoder'],
        ],
        [
            'label' => 'Recording',
            'meetly' => ['yes', '<strong>Every plan</strong>, in the browser, with studio effects. Saved as an MP4 on your own computer; a small LemonJuice mark on ' . $free['name']],
            'zoom' => ['yes', 'Basic: on your computer. Pro: also 10 GB in Zoom’s cloud'],
            'meet' => ['paid', 'Business Standard (US$14/user/month) and up'],
            'teams' => ['yes', 'Teams Essentials includes recordings and transcripts'],
        ],
        [
            'label' => 'Whiteboard',
            'meetly' => ['yes', '<strong>Every plan</strong>: draw and highlight together on the stage, and save the board as a picture'],
            'zoom' => ['part', 'Basic and Pro: 3 editable boards; unlimited boards are a US$7/month add-on'],
            'meet' => ['app', 'No built-in board since Jamboard closed; add-ons such as FigJam, Lucidspark or Miro'],
            'teams' => ['yes', 'Microsoft Whiteboard in meetings with business licences; not in Teams (free)'],
        ],
        [
            'label' => 'Breakout rooms',
            'meetly' => ['yes', $onStarter . ': split the meeting into up to ' . \App\Services\Meet\MeetBreakouts::MAX_ROOMS . ' rooms, hand-picked or chosen by each person, with a timer; bring everyone back in one click'],
            'zoom' => ['yes', 'Basic and Pro: up to 100 rooms'],
            'meet' => ['paid', 'Business Standard (US$14/user/month) and up, not Business Starter: up to 100 rooms'],
            'teams' => ['paid', 'Up to 50 rooms. Microsoft’s Q&A says Microsoft 365 Business Basic and up, not Teams Essentials; people on Teams (free) can’t be put in a room'],
        ],
        [
            'label' => 'AI meeting notes',
            'meetly' => ['yes', $onStarter . ': a summary, decisions and action items after each meeting. 1 AI credit for every 10 minutes, from the plan’s ' . $starter['transcriptionMinutes'] . ' AI credits a month, or none with your own AI key or a model on your own computer'],
            'zoom' => ['yes', 'Pro: unlimited meeting summaries. Basic: 3 meetings a month'],
            'meet' => ['paid', '“Take notes for me” from Business Standard, not Business Starter; Google AI Pro or Ultra for personal accounts'],
            'teams' => ['paid', 'Intelligent recap needs the Teams Premium add-on or a Microsoft Copilot licence'],
        ],
        [
            'label' => 'Mini window over other apps',
            'meetly' => ['yes', '<strong>Every plan</strong>: in Chrome and Edge with microphone, camera and hand buttons, opening by itself when you leave the tab; the stage alone in Safari; not in Firefox'],
            'zoom' => ['part', 'A floating thumbnail window in the Zoom desktop app; not documented for the web app'],
            'meet' => ['part', 'Every account, but only in Chrome on a computer'],
            'teams' => ['yes', 'A smaller meeting window in the desktop app, and in Teams for web in Edge or Chrome'],
        ],
        [
            'label' => 'Control a shared screen',
            'meetly' => ['yes', '<strong>Every plan</strong>: ask to use the mouse and keyboard of someone sharing from Windows; they say yes in the meeting and in a small LemonJuice app, and their own mouse pauses you'],
            'zoom' => ['yes', 'Request or give remote control in the Zoom desktop app; iPad, Android and Linux can only be given control, iPhones not at all'],
            'meet' => ['app', 'Not in Meet; Chrome Remote Desktop, a separate app, reaches another computer'],
            'teams' => ['yes', 'Give or request control of shared content; not on mobile or Linux'],
        ],
        ...(\App\Support\TeamPack::pricing()['enabled'] ? [[
            'label' => 'Your team in one account',
            'meetly' => ['yes', '<strong>' . \App\Support\TeamPack::offer() . ' for up to ' . \App\Support\TeamPack::seatsLabel() . '</strong> on top of your plan: they work in your account with their own logins, each in only the parts you allow'],
            'zoom' => ['yes', 'Priced per user: ' . $teamSeats . ' people on Pro are US$' . number_format(16.99 * $teamSeats, 2) . ' a month billed monthly'],
            'meet' => ['yes', 'Priced per user: ' . $teamSeats . ' people on Business Starter are US$' . number_format(7 * $teamSeats) . ' a month with a 1-year commitment'],
            'teams' => ['yes', 'Priced per user: ' . $teamSeats . ' people on Teams Essentials are US$' . number_format(4 * $teamSeats) . ' a month, paid yearly'],
        ]] : []),
    ];

    $statuses = [
        'yes' => ['circle-check', 'text-brand-600', 'Included'],
        'paid' => ['circle-dollar-sign', 'text-amber-500', 'Costs more'],
        'part' => ['circle-minus', 'text-amber-500', 'Partly'],
        'app' => ['app-window', 'text-amber-500', 'Separate app'],
        'dev' => ['code-xml', 'text-amber-500', 'Developers only'],
        'no' => ['circle-x', 'text-ink-400', 'No'],
    ];
    $included = collect($columns)->map(fn ($name, $key) => collect($featureRows)->where(fn ($row) => $row[$key][0] === 'yes')->count());
    $total = count($featureRows);

    $sources = [
        ['Zoom pricing', 'https://zoom.us/pricing'],
        ['Zoom Webinars and Events pricing', 'https://zoom.us/pricing/events'],
        ['Zoom Webinars vs Webinars Plus', 'https://www.zoom.com/en/products/webinars/solutions/webinars-vs-webinars-plus/'],
        ['Zoom: Live Streaming app', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0060769'],
        ['Zoom: webinar resources (link cards)', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0058432'],
        ['Zoom: Content Studio', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0087922'],
        ['Zoom blog: Content Studio', 'https://www.zoom.com/en/blog/content-studio-repurposing/'],
        ['Zoom Clips: trimming', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0057723'],
        ['Zoom: Production Studio', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0057903'],
        ['Zoom: event production', 'https://www.zoom.com/en/products/webinars/features/event-production/'],
        ['Zoom blog: Zoom Slides', 'https://www.zoom.com/en/blog/zoom-slides-getting-started/'],
        ['Zoom AI Productivity Suite pricing', 'https://zoom.us/pricing/ai-productivity-suite'],
        ['Zoom: quizzes', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0066403'],
        ['Zoom: certificates', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0083983'],
        ['Zoom: backgrounds and filters', 'https://www.zoom.com/en/products/virtual-meetings/features/backgrounds-filters/'],
        ['Zoom: meeting registration and branding', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0065026'],
        ['Zoom Webinars: reminder e-mails', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0065074'],
        ['Zoom: meeting reports', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0073594'],
        ['Zoom: webhooks', 'https://developers.zoom.us/docs/api/webhooks/'],
        ['Zoom App Marketplace: CRM Connector', 'https://marketplace.zoom.us/apps/jy1TAeWfTS6Fijkdym9IaA'],
        ['Zoom Webinars: analytics', 'https://www.zoom.com/en/products/webinars/features/analytics'],
        ['Zoom Scheduler pricing', 'https://zoom.us/pricing/scheduler'],
        ['Zoom Whiteboard pricing', 'https://zoom.us/pricing/whiteboard'],
        ['Zoom: remote control', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0065790'],
        ['Google Workspace pricing', 'https://workspace.google.com/pricing'],
        ['Google Meet: free meeting limits', 'https://support.google.com/meet/answer/7317473'],
        ['Google Meet features by Workspace edition', 'https://knowledge.workspace.google.com/admin/meet/compare-meet-features-across-google-workspace-editions'],
        ['Google Meet: live streaming to YouTube', 'https://support.google.com/meet/answer/12383549'],
        ['Google Vids: edit videos', 'https://workspaceupdates.googleblog.com/2025/08/edit-google-drive-videos-in-vids.html'],
        ['Google Meet: video recaps', 'https://workspaceupdates.googleblog.com/2026/12/catch-up-on-missed-meetings-with-video-recaps-in-Google-Meet.html'],
        ['Google Meet: present Slides', 'https://support.google.com/meet/answer/13882437'],
        ['Google Meet: polls', 'https://support.google.com/meet/answer/10165071'],
        ['Google Meet: Q&A', 'https://support.google.com/meet/answer/10146000'],
        ['Google Meet and Brandlive', 'https://workspace.google.com/blog/product-announcements/google-meet-partners-brandlive-broadens-support-large-scale-online-events-and-webinars'],
        ['Google Meet: attendance reports', 'https://support.google.com/meet/answer/10090454'],
        ['Google Workspace Events API for Meet', 'https://developers.google.com/workspace/events/guides/events-meet'],
        ['Google Calendar: appointment schedules', 'https://support.google.com/calendar/answer/16287038'],
        ['Google Workspace: the next phase of whiteboarding', 'https://workspaceupdates.googleblog.com/2023/09/the-next-phase-of-digital-whiteboarding-for-google-workspace.html'],
        ['Google Meet: present during a meeting', 'https://support.google.com/meet/answer/9308856'],
        ['Chrome Remote Desktop', 'https://support.google.com/chrome/answer/1649523'],
        ['Microsoft Teams Essentials', 'https://www.microsoft.com/en-us/microsoft-teams/essentials'],
        ['Microsoft Teams: business plans', 'https://www.microsoft.com/en-us/microsoft-teams/compare-microsoft-teams-business-options'],
        ['Microsoft Teams (free)', 'https://www.microsoft.com/en-us/microsoft-teams/free'],
        ['Microsoft 365 price update, July 2026', 'https://www.microsoft.com/en-us/licensing/news/2026-m365-packaging-pricing-updates'],
        ['Microsoft Teams: meetings and events features', 'https://learn.microsoft.com/en-us/microsoftteams/meetings-events-feature-comparison'],
        ['Microsoft Teams: streaming with RTMP-Out', 'https://learn.microsoft.com/en-us/microsoftteams/stream-teams-meetings'],
        ['Microsoft Clipchamp service description', 'https://learn.microsoft.com/en-us/office365/servicedescriptions/windows-365-service-description/microsoft-clipchamp-service-description'],
        ['Clipchamp: export resolution', 'https://support.microsoft.com/en-us/clipchamp/how-to-choose-the-right-export-resolution'],
        ['Clipchamp: voice recorder', 'https://support.microsoft.com/clipchamp/how-to-use-the-voice-recorder'],
        ['Clipchamp: noise suppression', 'https://support.microsoft.com/clipchamp/how-to-use-noise-suppression'],
        ['PowerPoint Live in Teams', 'https://support.microsoft.com/en-us/powerpoint/present-from-powerpoint-live-in-microsoft-teams'],
        ['Microsoft Teams: polls', 'https://support.microsoft.com/en-us/forms/poll-attendees-during-a-teams-meeting'],
        ['Microsoft Teams: Q&A', 'https://support.microsoft.com/en-us/teams/meetings/q-a-in-microsoft-teams'],
        ['Microsoft Teams: town hall production tools', 'https://support.microsoft.com/office/control-town-hall-production-tools-in-microsoft-teams-8a19026b-43d1-45e3-b306-35610d83e5f1'],
        ['Microsoft Teams: customise a webinar', 'https://support.microsoft.com/office/customize-a-webinar-in-microsoft-teams-20491c28-863f-479b-8f61-85046d124f10'],
        ['Microsoft Teams: attendance reports', 'https://support.microsoft.com/teams/meetings/manage-meeting-attendance-reports-in-microsoft-teams'],
        ['Microsoft Teams: attendance and engagement report', 'https://learn.microsoft.com/en-us/microsoftteams/teams-analytics-and-reports/meeting-attendance-report'],
        ['Microsoft Teams: town hall insights', 'https://support.microsoft.com/office/town-hall-insights-in-microsoft-teams-def99575-61bf-4ea2-ad0e-c6e75dce7741'],
        ['Microsoft Graph: online meeting notifications', 'https://learn.microsoft.com/en-us/graph/changenotifications-for-onlinemeeting'],
        ['Microsoft Bookings overview', 'https://learn.microsoft.com/en-us/microsoft-365/bookings/bookings-overview'],
        ['Zoom: breakout rooms', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0062540'],
        ['Zoom: floating thumbnail window', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0063672'],
        ['Google Meet: breakout rooms', 'https://support.google.com/meet/answer/13054147'],
        ['Google Workspace: compare Business editions', 'https://knowledge.workspace.google.com/admin/getting-started/editions/compare-business-editions'],
        ['Google Meet: “Take notes for me” availability', 'https://workspaceupdates.googleblog.com/2026/12/take-notes-for-me-and-meeting-transcripts-in-Google-Meet-expand-to-25-languages.html'],
        ['Google Meet: picture-in-picture', 'https://support.google.com/meet/answer/13665919'],
        ['Microsoft Teams: breakout rooms', 'https://support.microsoft.com/en-us/teams/meetings/manage-breakout-rooms-in-microsoft-teams'],
        ['Microsoft Q&A: Teams Essentials and breakout rooms', 'https://learn.microsoft.com/en-us/answers/questions/5626835/i-signed-up-for-teams-essential-yesterday-so-i-cou'],
        ['Microsoft Teams: intelligent recap', 'https://support.microsoft.com/en-us/teams/meetings/recap-in-microsoft-teams'],
        ['Microsoft Teams: multitask during a meeting', 'https://support.microsoft.com/en-us/teams/meetings/multitask-during-a-microsoft-teams-meeting'],
        ['Microsoft Teams: give and take control', 'https://support.microsoft.com/en-us/office/present-content-in-microsoft-teams-meetings-fcc2bf59-aecd-4481-8f99-ce55dd836ce8'],
    ];
@endphp
<x-layouts.marketing
    title="LemonJuice.io vs Zoom, Google Meet & Microsoft Teams"
    description="LemonJuice vs Zoom, Google Meet and Microsoft Teams, feature by feature: studio, going live, selling on screen, editing, AI clips, webinars and prices."
    :canonical="route('compare')"
    :schema="$schema">

    <x-marketing.page-hero crumb="Compare" eyebrow="Compare"
        title="LemonJuice vs Zoom, Google Meet and Teams"
        lead="One plan{{ Currency::usd() ? '' : ' in pesos' }} has what the big apps spread across pricier plans, add-ons and separate apps: a live studio, going live with comments on screen, selling on screen, a video editor with AI clips, a converter and a sound editor, contacts with customer analytics, slides, polls, certificates and pre-recorded webinars.">
        <a href="#features-table" class="btn btn-lg btn-primary">See it feature by feature <x-lucide-arrow-down class="size-5" /></a>
        <a href="{{ route('pricing') }}" class="btn btn-lg btn-light">LemonJuice pricing</a>
    </x-marketing.page-hero>

    {{-- Score: features included on the plan compared --}}
    <section class="pb-10" aria-labelledby="score-title">
        <div class="container-page">
            <div class="mx-auto max-w-4xl rounded-[2rem] bg-ink-950 p-6 text-white shadow-lift sm:p-10">
                <h2 id="score-title" class="text-2xl heading-display sm:text-3xl">{{ $total }} things people ask for. Who includes them?</h2>
                <p class="mt-2 text-sm leading-6 text-ink-300">Counted from the table below: included on each app's entry paid plan ({{ $starter['name'] }} for LemonJuice), with no add-on, no separate app and no developer work.</p>
                <ul class="mt-8 space-y-4">
                    @foreach ($columns as $key => $name)
                        <li class="grid grid-cols-[8.5rem_minmax(0,1fr)_3.5rem] items-center gap-3 sm:grid-cols-[11rem_minmax(0,1fr)_4rem]">
                            <span class="flex items-center gap-2 text-sm font-bold {{ $key === 'meetly' ? 'text-white' : 'text-ink-300' }}">@if ($key === 'meetly')<x-brand.mark size="size-5" />@endif {{ $name }}</span>
                            <span class="h-3 overflow-hidden rounded-full bg-white/10"><span class="block h-full rounded-full {{ $key === 'meetly' ? 'bg-lemon-400' : 'bg-ink-500' }}" style="width: {{ max(2, round($included[$key] / $total * 100)) }}%"></span></span>
                            <span class="text-right text-sm font-extrabold tabular-nums {{ $key === 'meetly' ? 'text-lemon-300' : 'text-ink-300' }}">{{ $included[$key] }}/{{ $total }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    {{-- Where LemonJuice wins --}}
    <section class="py-8" aria-labelledby="wins-title">
        <div class="container-page">
            <h2 id="wins-title" class="sr-only">Where LemonJuice is ahead</h2>
            <div class="reveal-group grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['coins', 'One price, in ' . Currency::words(), Currency::price($starter) . ' a month for unlimited meetings of up to ' . $starter['maxParticipants'] . ' people, going live, selling and AI clips. Webinars for up to ' . $maxWebinar . ' are ' . $offer . '.'],
                    ['wand-sparkles', 'A studio built in', 'Scenes, layers, bumpers and an audio mixer live, so you can drop OBS. Zoom keeps scenes for its pricier webinar plan.'],
                    ['radio', 'Go live and sell', 'Stream to Facebook, YouTube and TikTok with comments on screen, and show products with a Buy now button. No other app here sells on screen in a meeting.'],
                    ['scissors', 'Edit and post', 'A video editor and AI clips for Reels, Shorts and TikTok in the same app, where the others send you to a separate app or a preview.'],
                ] as [$icon, $title, $text])
                    <div class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
                        <span class="grid size-11 place-items-center rounded-2xl bg-lemon-400 text-ink-950 shadow-pop"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
                        <h3 class="mt-4 font-extrabold text-ink-900">{{ $title }}</h3>
                        <p class="mt-1.5 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Feature by feature --}}
    <section id="features-table" class="scroll-mt-20 py-16 sm:py-20" aria-labelledby="features-table-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Feature by feature" id="features-table-title" title="What each app gives you"
                lead="Built-in studio, going live, selling, editing, webinars, sign-ups and bookings, as published by each company on its own pages." />
            <ul class="mx-auto mt-8 flex max-w-4xl flex-wrap justify-center gap-x-5 gap-y-2 text-xs font-semibold text-ink-600" aria-label="What the marks mean">
                @foreach ($statuses as [$icon, $colour, $meaning])
                    <li class="flex items-center gap-1.5"><x-dynamic-component :component="'lucide-' . $icon" class="size-4 {{ $colour }}" /> {{ $meaning }}</li>
                @endforeach
            </ul>
            <p class="mt-6 text-center text-xs font-semibold text-ink-500 md:hidden">Swipe the table sideways to see every app <x-lucide-arrow-right class="inline size-3.5" /></p>
            <div class="relative mt-6 overflow-x-auto rounded-3xl bg-white shadow-soft ring-1 ring-ink-100 md:mt-8">
                <table class="w-full min-w-[68rem] text-left text-sm">
                    <caption class="sr-only">LemonJuice compared with Zoom Workplace, Google Meet and Microsoft Teams, feature by feature</caption>
                    <thead>
                        <tr class="border-b border-ink-100">
                            <th scope="col" class="sticky left-0 z-10 w-32 bg-white px-4 py-5 text-xs font-bold tracking-wide text-ink-500 uppercase sm:w-44 sm:px-5">Feature</th>
                            @foreach ($columns as $key => $name)
                                <th scope="col" class="min-w-[15rem] px-5 py-5 {{ $key === 'meetly' ? 'bg-ink-950 text-white' : 'text-ink-900' }}">
                                    <span class="flex items-center gap-2 text-base font-extrabold">@if ($key === 'meetly')<x-brand.mark size="size-6" />@endif {{ $name }}</span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ink-100">
                        @foreach ($featureRows as $row)
                            <tr class="align-top">
                                <th scope="row" class="sticky left-0 z-10 bg-white px-4 py-4 font-bold text-ink-900 shadow-[1px_0_0_rgb(28_29_22/0.06)] sm:px-5">{{ $row['label'] }}</th>
                                @foreach ($columns as $key => $name)
                                    @php [$status, $text] = $row[$key]; [$icon, $colour, $meaning] = $statuses[$status]; @endphp
                                    <td class="px-5 py-4 leading-6 {{ $key === 'meetly' ? 'bg-lemon-50 text-ink-800 [&_strong]:text-ink-950' : 'text-ink-600' }}">
                                        <span class="flex gap-2.5">
                                            <x-dynamic-component :component="'lucide-' . $icon" class="mt-0.5 size-5 shrink-0 {{ $colour }}" aria-hidden="true" />
                                            <span><span class="sr-only">{{ $meaning }}: </span>{!! $text !!}</span>
                                        </span>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    {{-- Plans and prices --}}
    <section id="table" class="scroll-mt-20 bg-ink-50/70 py-16 sm:py-20" aria-labelledby="table-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Plans & prices" id="table-title" title="What it costs"
                lead="Free plans and the cheapest paid plan of each. Competitor prices are their list prices in US dollars, per user." />
            <div class="relative mt-10 overflow-x-auto rounded-3xl bg-white shadow-soft ring-1 ring-ink-100">
                <table class="w-full min-w-[68rem] text-left text-sm">
                    <caption class="sr-only">Plans and prices of LemonJuice, Zoom Workplace, Google Meet and Microsoft Teams</caption>
                    <thead>
                        <tr class="border-b border-ink-100">
                            <th scope="col" class="sticky left-0 z-10 w-32 bg-white px-4 py-5 text-xs font-bold tracking-wide text-ink-500 uppercase sm:w-44 sm:px-5">What we compared</th>
                            @foreach ($columns as $key => $name)
                                <th scope="col" class="min-w-[15rem] px-5 py-5 {{ $key === 'meetly' ? 'bg-ink-950 text-white' : 'text-ink-900' }}">
                                    <span class="flex items-center gap-2 text-base font-extrabold">@if ($key === 'meetly')<x-brand.mark size="size-6" />@endif {{ $name }}</span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ink-100">
                        @foreach ($planRows as $row)
                            <tr class="align-top">
                                <th scope="row" class="sticky left-0 z-10 bg-white px-4 py-4 font-bold text-ink-900 shadow-[1px_0_0_rgb(28_29_22/0.06)] sm:px-5">{{ $row['label'] }}</th>
                                @foreach ($columns as $key => $name)
                                    <td class="px-5 py-4 leading-6 {{ $key === 'meetly' ? 'bg-lemon-50 text-ink-800 [&_strong]:text-ink-950' : 'text-ink-600' }}">{!! $row[$key] !!}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-4 text-xs leading-5 text-ink-500">
                List prices as checked in December 2026; competitors may change them. Every competitor fact comes from the company's own pages, checked on 28 December 2026 (controlling a shared screen on 31 December 2026). Zoom, Google and Microsoft prices are the US-dollar list prices shown on their own pages, before tax and before limited-time discounts.
                "Not documented" means we could not find it in the company's own help pages. <a href="#sources" class="font-semibold text-ink-900 underline decoration-lemon-400 underline-offset-2 hover:decoration-ink-900">Sources</a>
            </p>
            <div class="mt-8 rounded-3xl bg-white p-6 ring-1 ring-ink-100 sm:p-8">
                <h3 class="font-extrabold text-ink-900">Good to know</h3>
                <p class="mt-2 text-sm leading-6 text-ink-600">LemonJuice runs in the browser. Meetings hold up to {{ $starter['maxParticipants'] }} people and webinars up to {{ $maxWebinar }}, where {{ WebinarStage::SEATS }} people talk at a time. Our {{ $free['name'] }} plan is for {{ $onFree }}; the free plans of Zoom, Google Meet and Teams let up to 100 people in. Controlling someone's shared screen works when they share from Windows, with a small LemonJuice app; the Zoom and Teams desktop apps also take control on a Mac. For free group calls, town halls of 1,000 or a dial-in phone number, pick one of those. For small groups, webinars, live shows and selling, LemonJuice gives you far more for less.</p>
            </div>
        </div>
    </section>

    <x-marketing.faq :items="$faqs" title="Comparison questions" />

    {{-- Sources --}}
    <section id="sources" class="pb-16" aria-labelledby="sources-title">
        <div class="container-page">
            <div class="rounded-3xl bg-ink-50 p-6 ring-1 ring-ink-100 sm:p-8">
                <h2 id="sources-title" class="text-base font-extrabold text-ink-900">Sources</h2>
                <p class="mt-1 text-xs text-ink-500">Checked on 28 December 2026; controlling a shared screen on 31 December 2026. Product names and trademarks belong to their owners; LemonJuice is not affiliated with them.</p>
                <ul class="mt-4 grid grid-cols-1 gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
                    @foreach ($sources as [$label, $url])
                        <li><a href="{{ $url }}" rel="nofollow noopener" target="_blank" class="inline-flex items-start gap-1.5 text-ink-600 hover:text-ink-950"><x-lucide-external-link class="mt-0.5 size-3.5 shrink-0" /> {{ $label }}</a></li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    <x-marketing.cta title="Get more than Zoom, for less. Try LemonJuice free." />
</x-layouts.marketing>
