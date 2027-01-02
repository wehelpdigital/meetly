<?php

namespace App\Http\Controllers;

use App\Models\SupportTicket;
use App\Services\Calendar\CalendarLinks;
use App\Services\Cloud\CloudSave;
use App\Services\Meet\WebinarStage;
use App\Services\Usage\StorageBoosts;
use App\Support\Currency;
use App\Support\Plans;
use App\Support\TeamPack;
use App\Support\WebinarTime;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

/**
 * The public site: home, product pages, pricing, compare, use cases and the
 * company/legal pages. Prices and limits always come from the live plan
 * catalogue (Plans::onSale(): Free and Starter), the webinar time prices
 * (WebinarTime) and the storage packs (StorageBoosts), so a change in DS AXIS
 * shows up here without a deploy. Both plans have nearly every feature;
 * live streaming, products on screen and pre-recorded webinars are on
 * Starter only (User::isPaying()). Pro and
 * Business are retired and never shown.
 */
class MarketingController extends Controller
{
    public function home(): View
    {
        $faqs = $this->homeFaqs();

        return view('marketing.home', [
            'plans' => Plans::onSale(),
            'webinar' => WebinarTime::pricing(),
            'faqs' => $faqs,
            'schema' => [$this->softwareApplication(), $this->faqPage($faqs, route('home'))],
        ]);
    }

    public function features(): View
    {
        return view('marketing.features', [
            'plans' => Plans::onSale(),
            'webinar' => WebinarTime::pricing(),
            'storagePacks' => StorageBoosts::packs(),
            'schema' => [$this->softwareApplication(), $this->breadcrumbs(['Features' => route('features')])],
        ]);
    }

    public function studio(): View
    {
        $faqs = $this->studioFaqs();

        return view('marketing.studio', [
            'plans' => Plans::onSale(),
            'faqs' => $faqs,
            'schema' => [
                $this->breadcrumbs(['Live Studio' => route('studio')]),
                $this->faqPage($faqs, route('studio')),
            ],
        ]);
    }

    public function pricing(): View
    {
        $faqs = $this->pricingFaqs();

        return view('marketing.pricing', [
            'plans' => Plans::onSale(),
            'webinar' => WebinarTime::pricing(),
            'storagePacks' => StorageBoosts::packs(),
            'faqs' => $faqs,
            'schema' => [
                $this->softwareApplication(),
                $this->breadcrumbs(['Pricing' => route('pricing')]),
                $this->faqPage($faqs, route('pricing')),
            ],
        ]);
    }

    public function compare(): View
    {
        $faqs = $this->compareFaqs();

        return view('marketing.compare', [
            'plans' => Plans::onSale(),
            'webinar' => WebinarTime::pricing(),
            'faqs' => $faqs,
            'schema' => [
                $this->breadcrumbs(['Compare' => route('compare')]),
                $this->faqPage($faqs, route('compare')),
            ],
        ]);
    }

    public function useCases(): View
    {
        return view('marketing.use-cases', [
            'plans' => Plans::onSale(),
            'webinar' => WebinarTime::pricing(),
            'schema' => [$this->breadcrumbs(['Use cases' => route('use-cases')])],
        ]);
    }

    public function about(): View
    {
        return view('marketing.about', [
            'plans' => Plans::onSale(),
            'schema' => [$this->breadcrumbs(['About' => route('about')])],
        ]);
    }

    public function contact(): View
    {
        return view('marketing.contact', [
            'supportEmail' => Plans::payments()['supportEmail'] ?? config('meetly.support_email'),
            'formAction' => Route::has('contact.send') ? route('contact.send') : null,
            'categories' => SupportTicket::CATEGORIES,
            'schema' => [$this->breadcrumbs(['Contact' => route('contact')])],
        ]);
    }

    public function privacy(): View
    {
        return $this->legal('privacy', 'Privacy policy', '31 December 2026');
    }

    public function terms(): View
    {
        return $this->legal('terms', 'Terms of service');
    }

    public function refunds(): View
    {
        return $this->legal('refunds', 'Refund policy', '31 December 2026');
    }

    private function legal(string $page, string $label, string $updated = '28 December 2026'): View
    {
        return view('marketing.'.$page, [
            'plans' => Plans::onSale(),
            'webinar' => WebinarTime::pricing(),
            'storagePacks' => StorageBoosts::packs(),
            'supportEmail' => Plans::payments()['supportEmail'] ?? config('meetly.support_email'),
            'updated' => $updated,
            'schema' => [$this->breadcrumbs([$label => route($page)])],
        ]);
    }

    /**
     * Meetly as a web app: one offer per plan on sale, plus webinar time (from Plans/WebinarTime).
     *
     * @return array<string, mixed>
     */
    private function softwareApplication(): array
    {
        $offers = [];
        foreach (Plans::onSale() as $plan) {
            $offers[] = [
                '@type' => 'Offer',
                'name' => 'LemonJuice.io '.$plan['name'],
                'description' => Plans::peopleLabel($plan['maxParticipants']).', '.lcfirst(Plans::monthlyLabel($plan['monthlyMinutes'])).($plan['price'] > 0 ? ', every feature, live streaming included, paid by the month or the year' : ', the studio, recording and webinars, free forever'),
                'price' => number_format(Currency::amount($plan), 2, '.', ''),
                'priceCurrency' => Currency::code(),
                'url' => route('pricing'),
                'availability' => 'https://schema.org/InStock',
            ];
        }

        $webinar = WebinarTime::pricing();
        if ($webinar['enabled']) {
            $offers[] = [
                '@type' => 'Offer',
                'name' => 'LemonJuice.io webinar time',
                'description' => Plans::minutesLabel($webinar['hours'] * 60).' of webinars for up to '.$webinar['maxPeople'].' people, one price whatever the size of the audience. On any plan, valid '.WebinarTime::validityLabel().'.',
                'price' => number_format(Currency::amount($webinar), 2, '.', ''),
                'priceCurrency' => Currency::code(),
                'url' => route('pricing').'#webinar-time',
                'availability' => 'https://schema.org/InStock',
            ];
        }

        return [
            '@type' => 'SoftwareApplication',
            '@id' => url('/').'#app',
            'name' => 'LemonJuice.io',
            'applicationCategory' => 'BusinessApplication',
            'applicationSubCategory' => 'CommunicationApplication',
            'operatingSystem' => 'Web',
            'url' => route('home'),
            'image' => asset('brand/og-image.png'),
            'description' => 'Don’t create just a meeting. Create everything. LemonJuice is a meeting and webinar app for the Philippines with a live studio that replaces OBS, browser recording saved on your own computer, live streaming, selling on screen, a video editor with AI clips, a sound editor, and contacts with customer analytics. Prices in '.Currency::words().'.',
            'featureList' => array_values(array_filter([
                'HD video meetings in the browser',
                'Webinars with a stage, raised hands and audience chat',
                'Webinars for up to '.$webinar['maxPeople'].' people on any plan, with webinar time bought only when you need it',
                'Live streaming to Facebook, YouTube, TikTok and other platforms, with their comments in the meeting and on screen',
                'Products on screen with a price and a link, and codes viewers type in the comments to get the link',
                'Pre-recorded webinars that play a video by themselves at a set time',
                'Join forms, webinars and videos you can put on your own website',
                'Live Studio: scenes with cut, fade and bumper transitions, cameras, screens, images, logos, text and video clips placed freely, layers, an audio mixer, a branding kit and scene templates',
                'Lower thirds, banners, soundboard, music, falling effects, Philippine occasion packs, hot-seat timer',
                'Screen sharing, slides, whiteboard, chat, file sharing, reactions and a waiting room',
                'Remote control of a shared screen, once the person sharing allows it (Windows)',
                'Breakout rooms: split a meeting into up to 10 smaller rooms and bring everyone back',
                'AI meeting notes: a summary, decisions and action items after each meeting',
                'A mini window that keeps the meeting on top while you work in other tabs',
                'One-click lock that stops anyone new from joining',
                'Recording in the browser, exactly as everyone sees it, saved as an MP4 on your computer',
                'A video editor in the browser: cut, titles, music, filters and layers, saved back to your computer',
                'AI clips that pick the best moments of a video for Reels, Shorts and TikTok',
                'Bumper videos between Studio scenes',
                'Slides made in the app: 200 layouts and 200 templates, shown on the stage',
                'Polls, quizzes with a leaderboard, and questions the host puts on screen',
                'Certificates of attendance sent by themselves after each session',
                'Your brand on join pages, join forms, e-mail reminders, attendance export and webhooks',
                'Booking pages that create meetings, in each visitor\'s time zone',
                CalendarLinks::app() ? 'Booking pages that check your Google Calendar and add each booking to it' : null,
                TeamPack::pricing()['enabled'] ? 'Team accounts: people you work with use your account, each with only the parts you allow' : null,
                'A video converter in the browser that makes videos smaller or changes their format',
                'A sound editor: record, cut and add effects, then play the sounds in meetings and videos',
                'Contacts saved by themselves from join forms, bookings and meetings, tagged by meeting, with each person\'s timeline',
                'Customer analytics: an engagement score for each person, and who came back, stayed and clicked',
                'Light and dark mode',
            ])),
            'publisher' => ['@id' => url('/').'#organization'],
            'offers' => $offers,
        ];
    }

    /**
     * @param  array<string, string>  $trail  label => URL, after "Home"
     * @return array<string, mixed>
     */
    private function breadcrumbs(array $trail): array
    {
        $items = [['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => route('home')]];
        foreach (array_keys($trail) as $index => $label) {
            $items[] = ['@type' => 'ListItem', 'position' => $index + 2, 'name' => $label, 'item' => $trail[$label]];
        }

        return ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }

    /**
     * @param  array<int, array{q: string, a: string}>  $faqs
     * @return array<string, mixed>
     */
    private function faqPage(array $faqs, string $url): array
    {
        return [
            '@type' => 'FAQPage',
            '@id' => $url.'#faq',
            'mainEntity' => array_map(fn (array $faq) => [
                '@type' => 'Question',
                'name' => $faq['q'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq['a']],
            ], $faqs),
        ];
    }

    /** @return array<int, array{q: string, a: string}> */
    private function homeFaqs(): array
    {
        $free = Plans::get('free');
        $starter = Plans::get('starter');
        $webinar = WebinarTime::pricing();

        return [
            [
                'q' => 'What can I create with LemonJuice?',
                'a' => 'Everything around a meeting, in your browser. Run meetings and webinars with a live studio, go live on Facebook, YouTube and TikTok, sell on screen, record the show to your computer, cut it into videos and AI clips, make slides and sounds, take sign-ups and bookings, and keep everyone who came as a contact. Every plan has the studio, recording, webinars, the video editor, the converter, the sound editor, join forms, booking pages and contacts; live streaming, products on screen, AI clips and customer analytics come with '.$starter['name'].'.',
            ],
            [
                'q' => 'Is LemonJuice free?',
                'a' => 'Yes. The '.$free['name'].' plan is for 1-on-1 meetings, you and one guest, with '.Plans::monthlyLabel($free['monthlyMinutes']).', no time limit on a meeting, and the studio, recording and webinars included. No card needed. '.$starter['name'].' costs '.Currency::price($starter).' a month for unlimited meetings of up to '.$starter['maxParticipants'].' people.',
            ],
            [
                'q' => 'Do my guests need an account or an app?',
                'a' => 'No. Guests join from your meeting link in a modern browser (Chrome, Edge, Safari or Firefox) on a phone, tablet or computer. Only the host needs a LemonJuice account.',
            ],
            [
                'q' => 'How does paying work?',
                'a' => 'Pick a plan for a month or a year and pay once at checkout. Buy webinar time only when you run a webinar for a bigger audience. Nothing renews by itself: when a paid plan ends, your account goes back to Free.',
            ],
            [
                'q' => 'Can I record my meetings?',
                'a' => 'Yes, on every plan. The host records the meeting in the browser, exactly as everyone sees it, studio scenes and effects included. The recording is saved as an MP4 on your own computer, in a folder you choose before you press Record. LemonJuice does not upload it to its servers or keep a copy.'
                    .(CloudSave::offered() ? ' Connect your Google Drive or Dropbox and a copy goes there too, straight from your browser.' : '')
                    .' On '.$free['name'].', it shows a small LemonJuice mark.',
            ],
            [
                'q' => 'What is the difference between a meeting and a webinar?',
                'a' => 'In a meeting everyone sees, hears and talks to everyone: 2 people on '.$free['name'].', up to '.$starter['maxParticipants'].' on '.$starter['name'].'. A webinar has an audience: up to '.$webinar['maxPeople'].' people can join, '.WebinarStage::SEATS.' at a time are on the stage and can talk, and the rest watch a few seconds behind, chat, react and raise a hand.',
            ],
            [
                'q' => 'Can I run webinars on LemonJuice?',
                'a' => 'Yes, on any plan, '.$free['name'].' included. For an audience of up to '.$webinar['maxPeople'].' people you buy webinar time: '.WebinarTime::offer().', one price however many people watch. What you do not use stays for next time. A webinar with no more people than your plan holds needs none. A webinar on webinar time shows no LemonJuice mark, on either plan.',
            ],
            [
                'q' => 'Does LemonJuice keep a list of the people who join?',
                'a' => 'Yes, on every plan. Everyone who registers, books a call or joins with their e-mail is saved in your Contacts, with their join form answers and a tag for the meeting they came to. Each person has a timeline of when they joined and left, what they clicked and what they asked. You choose in each meeting\'s Contacts step whether people are added and which tags they get. '.$starter['name'].' adds customer analytics, with an engagement score for each person.',
            ],
            [
                'q' => 'Can I stream to Facebook, YouTube or TikTok?',
                'a' => 'Yes, on '.$starter['name'].'. You can send a meeting or a webinar live to Facebook, YouTube, TikTok and other platforms, and it needs no webinar time. You need a Windows computer with our small app, LemonJuice Streamer. Facebook and YouTube comments come into the meeting, where you can read them and put them on screen.',
            ],
        ];
    }

    /** @return array<int, array{q: string, a: string}> */
    private function pricingFaqs(): array
    {
        $free = Plans::get('free');
        $starter = Plans::get('starter');
        $webinar = WebinarTime::pricing();

        return [
            [
                'q' => 'What is the difference between '.$free['name'].' and '.$starter['name'].'?',
                'a' => $free['name'].' is for 1-on-1 meetings, '.Plans::monthlyLabel($free['monthlyMinutes']).', and puts a small LemonJuice mark on your meetings, recordings and edited videos. '.$starter['name'].' holds up to '.$starter['maxParticipants'].' people, has no monthly limit and no mark, and comes with '.Plans::storageLabel($starter['storageMb']).' of storage instead of '.Plans::storageLabel($free['storageMb']).'. Only '.$starter['name'].' has live streaming to Facebook, YouTube and TikTok, products on screen and pre-recorded webinars.',
            ],
            [
                'q' => 'How do the '.number_format($free['monthlyMinutes']).' free minutes work?',
                'a' => 'They count only while you and your guest are both in, so waiting alone costs nothing. One call can be as long as you like. If the minutes run out during a meeting, that meeting can still finish. After that, guests can join again when you get new minutes the next month, or as soon as you get '.$starter['name'].'.',
            ],
            [
                'q' => 'Are meetings on '.$starter['name'].' really unlimited?',
                'a' => 'Yes. Hold as many meetings of up to '.$starter['maxParticipants'].' people as you like, with no monthly limit and no time limit on a meeting.',
            ],
            [
                'q' => 'What is webinar time?',
                'a' => 'It is what you need to run a webinar for more people than your plan holds, up to '.$webinar['maxPeople'].'. It costs '.WebinarTime::offer().' and works like a balance: a 90-minute webinar uses 90 minutes, and the rest stays for next time.',
            ],
            [
                'q' => 'Does the price depend on how many people watch?',
                'a' => 'No. It is one price whether 20 people come or '.$webinar['maxPeople'].'. Up to '.WebinarStage::SEATS.' people at a time are on the stage and can talk; everyone else watches a few seconds behind, chats, reacts and raises a hand.',
            ],
            [
                'q' => 'When does webinar time count?',
                'a' => 'Only while you are on air with more people in than your plan holds. Practising before you go on air is free. A webinar with no more people than your plan holds ('.$starter['maxParticipants'].' on '.$starter['name'].') uses none.',
            ],
            [
                'q' => 'Do I need '.$starter['name'].' to run a webinar?',
                'a' => 'No. You can buy webinar time on any plan, '.$free['name'].' too.',
            ],
            [
                'q' => 'What happens if my webinar time runs out during a webinar?',
                'a' => 'You can see the time you have left while you host. When it reaches zero there is a 5-minute grace period: buy more and the webinar carries on, or it ends for everyone.',
            ],
            [
                'q' => 'Does webinar time expire?',
                'a' => 'It lasts '.WebinarTime::validityLabel().' from the day you buy it. We always use the time that ends first, and you can see each purchase and its end date on your Billing page.',
            ],
            [
                'q' => 'Do I need webinar time to stream to Facebook or YouTube?',
                'a' => 'No. Live streaming to Facebook, YouTube, TikTok and other platforms comes with '.$starter['name'].' and uses no webinar time. You need a Windows computer with our small app, LemonJuice Streamer.',
            ],
            [
                'q' => 'How much storage do I get?',
                'a' => $free['name'].' has '.Plans::storageLabel($free['storageMb']).' and '.$starter['name'].' '.Plans::storageLabel($starter['storageMb']).', for the pictures, videos, music, logos and slides in your Studio library and the files shared in your meetings. Recordings do not count: they are saved on your own computer.'.$this->storagePacksSentence(),
            ],
            ...(TeamPack::pricing()['enabled'] ? [[
                'q' => 'Can my team work in one account?',
                'a' => 'Yes, with team accounts: '.TeamPack::offer().' on top of any plan, for a month or a year. Up to '.TeamPack::seatsLabel().' work in your account with their own logins, and you choose what each one can open: meetings and webinars, bookings, contacts, recordings and the rest. Billing and settings stay yours. Someone in more than one team picks where to work after logging in, and switches from the menu.',
            ]] : []),
            [
                'q' => 'Does my plan renew automatically?',
                'a' => 'No. You pay for one month or one year. When it ends, your account goes back to Free, so you are never charged by surprise. Renew any time from Billing.',
            ],
            Currency::usd() ? [
                'q' => 'How do I pay from outside the Philippines?',
                'a' => 'With PayPal, in US dollars. At checkout you are taken to PayPal to pay, and your plan, webinar time or storage is added as soon as PayPal confirms the payment.',
            ] : [
                'q' => 'How does paying with GCash work?',
                'a' => 'At checkout you send the amount to our GCash account, then upload the receipt and the reference number. Most payments are confirmed automatically. A few go to a person for review, and you can see the status on your payment page.',
            ],
            [
                'q' => 'Can I get a refund?',
                'a' => 'Unused webinar time and AI credits can be refunded if you ask within 7 days of buying them; what you have used cannot. For plans and team accounts, contact us within 7 days of paying. Our refund policy page has the details.',
            ],
        ];
    }

    /** " Need more? ...: 5 GB for ₱7, 20 GB for ₱26 ..." (US dollars outside the Philippines), or nothing when no pack is on sale. */
    private function storagePacksSentence(): string
    {
        $packs = collect(StorageBoosts::packs());
        if ($packs->isEmpty()) {
            return '';
        }
        $prices = $packs->map(fn (array $pack): string => $pack['label'].' for '.Currency::price($pack))->implode(', ');

        $gcashOnly = StorageBoosts::gcashOnlyLabels();

        return ' Need more? Add a storage pack on any plan: '.$prices.'. A pack lasts '.$packs->first()['days'].' days and does not renew by itself.'
            .($gcashOnly !== '' ? ' The '.$gcashOnly.' packs are paid with GCash.' : '');
    }

    /** @return array<int, array{q: string, a: string}> */
    private function studioFaqs(): array
    {
        $free = Plans::get('free');

        return [
            [
                'q' => 'Can LemonJuice replace OBS?',
                'a' => 'For meetings, shows, classes and webinars, yes. The Live Studio has scenes with cut and fade transitions, sources you place anywhere on the stage (cameras, screens, images, logos, text and video clips), layers and an audio mixer. It all runs inside the meeting in your browser, so there is nothing to install and no virtual camera to set up.',
            ],
            [
                'q' => 'Does the recording include the studio?',
                'a' => 'Yes. The recording is the host\'s stage, exactly what everyone sees: the scene, every source and overlay, lower thirds and effects, plus the audio mix of every voice, music, video clip and sound effect.',
            ],
            [
                'q' => 'Where is my recording saved?',
                'a' => 'On your own computer. In Chrome or Edge you choose a folder before you press Record, and the MP4 is written there as it records; other browsers download the file when you stop. LemonJuice does not upload it or keep a copy. Your Recordings page lists each one with its meeting, date and length, so you can tell which file is which.',
            ],
            [
                'q' => 'Can I edit my recordings?',
                'a' => 'Yes, on every plan. Press Edit on a recording, or open the Video editor, to cut and trim, add titles, music, pictures and logos, blur part of the picture, change the colours and stack layers. It works in your browser on a computer, tablet or phone, best in Chrome or Edge: the video opens from your device and the finished MP4 is saved back there. LemonJuice does not upload it. On '.$free['name'].', saved videos carry a small LemonJuice mark.',
            ],
            [
                'q' => 'Can I add more microphones or cameras?',
                'a' => 'Yes. Add extra cameras from your device as sources, and extra audio inputs to the mixer. Each channel has its own fader, mute button and live level meter.',
            ],
            [
                'q' => 'Is the Live Studio included on the Free plan?',
                'a' => 'Yes. The Live Studio and recording come with every plan, including Free. On Free, the meeting and its recordings show a small LemonJuice mark.',
            ],
            [
                'q' => 'What happens if my browser crashes while recording?',
                'a' => 'The recording is saved to your device as it happens, so a crash or a closed tab loses only a few seconds. You can finish saving the file when you come back.',
            ],
        ];
    }

    /**
     * Competitor facts here were checked on the competitors' own sites on 28 December 2026
     * (sources listed on the compare page, resources/views/marketing/compare.blade.php).
     *
     * @return array<int, array{q: string, a: string}>
     */
    private function compareFaqs(): array
    {
        $free = Plans::get('free');
        $starter = Plans::get('starter');
        $webinar = WebinarTime::pricing();

        return [
            [
                'q' => 'Is LemonJuice cheaper than Zoom?',
                'a' => 'For small groups, usually yes. LemonJuice '.$starter['name'].' costs '.Currency::price($starter).' a month for unlimited meetings of up to '.$starter['maxParticipants'].' people, priced in '.Currency::words().'. Zoom Pro was listed at US$16.99 per user per month (billed monthly) when we checked on 28 December 2026. Zoom Pro allows 100 participants in a meeting. A LemonJuice meeting holds '.$starter['maxParticipants'].'; for more people you run a webinar of up to '.$webinar['maxPeople'].', where '.WebinarStage::SEATS.' at a time can talk.',
            ],
            [
                'q' => 'Is the free plan better than Zoom\'s?',
                'a' => 'It depends on how you meet. Zoom\'s free plan holds up to 100 people, but each meeting stops after 40 minutes. LemonJuice '.$free['name'].' is for 1-on-1 meetings, '.Plans::monthlyLabel($free['monthlyMinutes']).', with no cut-off in the middle of a call, and the studio and recording included. If you need free calls for a group, Zoom, Google Meet or Teams is the better choice.',
            ],
            [
                'q' => 'Can Zoom go live and sell like LemonJuice?',
                'a' => 'Partly, and it costs more. Zoom Pro can stream a meeting to Facebook, YouTube or a custom RTMP address. Showing link cards, certificates of attendance and pre-recorded (simulive) webinars need Zoom Webinars Plus, listed from US$99 a month when we checked on 28 December 2026, and Zoom’s help pages do not mention putting viewer comments on screen or sending links for comment codes. LemonJuice '.$starter['name'].' does all of that for '.Currency::price($starter).' a month.',
            ],
            [
                'q' => 'Do I pay a monthly fee for webinars?',
                'a' => 'No. You can run webinars on any plan, and buy webinar time only when you need it: '.WebinarTime::offer().' for up to '.$webinar['maxPeople'].' people. Zoom sells webinars as a separate plan, listed from US$89 a month (billed monthly) when we checked on 28 December 2026.',
            ],
            [
                'q' => 'Can I control someone’s screen, like in Zoom?',
                'a' => 'Yes, on every plan. While someone shares their screen, click Control to ask. They allow it in the meeting, then once more in LemonJuice Remote Control, a small Windows app that installs nothing. Moving their own mouse pauses you, and Stop ends it. For now the person sharing needs a Windows computer. Zoom and Microsoft Teams have remote control too; Google Meet’s help pages do not mention it.',
            ],
            [
                'q' => 'Can I use LemonJuice instead of Google Meet or Microsoft Teams?',
                'a' => 'Yes, for meetings, classes, coaching, webinars and shows. If your organisation lives in Google Workspace or Microsoft 365 and needs their calendars, files and admin tools, those suites may suit you better.',
            ],
        ];
    }
}
