<?php

namespace App\Http\Controllers;

use App\Models\SupportTicket;
use App\Services\Meet\WebinarStage;
use App\Services\Usage\StorageBoosts;
use App\Support\Credits;
use App\Support\Plans;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

/**
 * The public site: home, product pages, pricing, compare, use cases and the
 * company/legal pages. Prices and limits always come from the live plan
 * catalogue (Plans::onSale(): Free and Starter) and the credit prices
 * (Credits), so a change in DS AXIS shows up here without a deploy. Pro,
 * Business and hour packs are retired and never shown.
 */
class MarketingController extends Controller
{
    public function home(): View
    {
        $faqs = $this->homeFaqs();

        return view('marketing.home', [
            'plans' => Plans::onSale(),
            'pricing' => Credits::pricing(),
            'faqs' => $faqs,
            'schema' => [$this->softwareApplication(), $this->faqPage($faqs, route('home'))],
        ]);
    }

    public function features(): View
    {
        return view('marketing.features', [
            'plans' => Plans::onSale(),
            'pricing' => Credits::pricing(),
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
            'pricing' => Credits::pricing(),
            'tiers' => Credits::tierTable(),
            'standardMax' => Credits::pricing()['freePeople'],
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
            'pricing' => Credits::pricing(),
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
            'pricing' => Credits::pricing(),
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
        return $this->legal('privacy', 'Privacy policy');
    }

    public function terms(): View
    {
        return $this->legal('terms', 'Terms of service');
    }

    public function refunds(): View
    {
        return $this->legal('refunds', 'Refund policy');
    }

    private function legal(string $page, string $label): View
    {
        return view('marketing.'.$page, [
            'plans' => Plans::onSale(),
            'pricing' => Credits::pricing(),
            'supportEmail' => Plans::payments()['supportEmail'] ?? config('meetly.support_email'),
            'updated' => '20 December 2026',
            'schema' => [$this->breadcrumbs([$label => route($page)])],
        ]);
    }

    /**
     * Meetly as a web app: one offer per plan on sale, plus credits with their bulk prices (from Plans/Credits).
     *
     * @return array<string, mixed>
     */
    private function softwareApplication(): array
    {
        $offers = [];
        foreach (Plans::onSale() as $plan) {
            $offers[] = [
                '@type' => 'Offer',
                'name' => 'Meetly '.$plan['name'],
                'description' => 'Meetings of up to '.$plan['maxParticipants'].' people'.($plan['price'] > 0 ? ', billed monthly; unlocks webinars and credits' : ', free forever'),
                'price' => number_format($plan['price'], 2, '.', ''),
                'priceCurrency' => 'PHP',
                'url' => route('pricing'),
                'availability' => 'https://schema.org/InStock',
            ];
        }

        $pricing = Credits::pricing();
        if ($pricing['enabled']) {
            $tiers = Credits::tierTable();
            $offers[] = [
                '@type' => 'Offer',
                'name' => 'Meetly credits',
                'description' => '1 credit = 1 person in a meeting, or '.$pricing['viewersPerCredit'].' viewers of a webinar, for 1 hour, in rooms of more than '.$pricing['freePeople'].' people. Valid '.Credits::validityLabel().'.',
                'price' => number_format($tiers[0]['price'], 2, '.', ''),
                'priceCurrency' => 'PHP',
                'priceSpecification' => array_map(fn (array $tier) => [
                    '@type' => 'UnitPriceSpecification',
                    'price' => number_format($tier['price'], 2, '.', ''),
                    'priceCurrency' => 'PHP',
                    'unitText' => 'credit',
                    'eligibleQuantity' => array_filter([
                        '@type' => 'QuantitativeValue',
                        'minValue' => $tier['from'],
                        'maxValue' => $tier['to'] ?? $pricing['max'],
                        'unitText' => 'credit',
                    ]),
                ], $tiers),
                'url' => route('pricing').'#credits',
                'availability' => 'https://schema.org/InStock',
            ];
        }

        return [
            '@type' => 'SoftwareApplication',
            '@id' => url('/').'#app',
            'name' => 'Meetly',
            'applicationCategory' => 'BusinessApplication',
            'applicationSubCategory' => 'CommunicationApplication',
            'operatingSystem' => 'Web',
            'url' => route('home'),
            'image' => asset('brand/og-image.png'),
            'description' => 'Video meeting and webinar app for the Philippines with a live studio that replaces OBS, and browser recording saved on your own computer. Prices in pesos; pay with GCash or PayPal.',
            'featureList' => [
                'HD video meetings in the browser',
                'Webinars with a stage, raised hands and audience chat',
                'Pay-as-you-go credits for meetings of up to '.$pricing['maxPeople'].' people and webinars of up to '.$pricing['maxWebinarPeople'],
                'Live Studio: scenes with cut and fade transitions, cameras, screens, images, logos, text and video clips placed freely, layers, an audio mixer, a branding kit and scene templates',
                'Lower thirds, banners, soundboard, music, falling effects, Philippine occasion packs, hot-seat timer',
                'Screen sharing, slides, whiteboard, chat, file sharing, reactions and a waiting room',
                'Recording in the browser, exactly as everyone sees it, saved as an MP4 on your computer',
                'Your brand on join pages, join forms, e-mail reminders, attendance export and webhooks',
                'Booking pages that create meetings, in each visitor\'s time zone',
            ],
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
        $pricing = Credits::pricing();
        $lowest = min(array_column(Credits::tierTable(), 'price'));

        return [
            [
                'q' => 'Is Meetly a good Zoom alternative in the Philippines?',
                'a' => 'Yes. Meetly gives you Zoom-style video meetings and webinars in your browser, with prices in pesos and payment by GCash or PayPal. Every plan also includes a Live Studio and browser recording. Zoom still offers things Meetly does not, such as very large webinars and phone dial-in. Our compare page lists both sides.',
            ],
            [
                'q' => 'Is Meetly free?',
                'a' => 'Yes. The Free plan lets you host meetings of up to '.$free['maxParticipants'].' people, each up to '.Plans::minutesLabel($free['maxMeetingMinutes']).' long, with no card needed. '.$starter['name'].' costs '.Plans::money($starter['price']).' a month for meetings of up to '.$starter['maxParticipants'].' people.',
            ],
            [
                'q' => 'Do my guests need an account or an app?',
                'a' => 'No. Guests join from your meeting link in a modern browser (Chrome, Edge, Safari or Firefox) on a phone, tablet or computer. Only the host needs a Meetly account.',
            ],
            [
                'q' => 'How do I pay?',
                'a' => 'With GCash or PayPal. Pick a plan for a month or a year and pay once. Buy credits only when you need a bigger room. Nothing renews by itself: when a paid plan ends, your account goes back to Free.',
            ],
            [
                'q' => 'Can I record my meetings?',
                'a' => 'Yes. The host records the meeting in the browser, exactly as everyone sees it, studio scenes and effects included. The recording is saved as an MP4 on your own computer, in a folder you choose before you press Record. Meetly does not upload it or keep a copy.',
            ],
            [
                'q' => 'How many people can join a meeting?',
                'a' => 'Free: up to '.$free['maxParticipants'].'. '.$starter['name'].': up to '.$starter['maxParticipants'].', as many meetings as you like. For meetings of up to '.$pricing['maxPeople'].' people and webinars of up to '.$pricing['maxWebinarPeople'].', '.$starter['name'].' accounts use credits: 1 credit is 1 person in a meeting, or '.$pricing['viewersPerCredit'].' viewers of a webinar, for 1 hour, from '.Plans::money($lowest).' each.',
            ],
            [
                'q' => 'Can I run webinars on Meetly?',
                'a' => 'Yes, on '.$starter['name'].'. You and your speakers are on stage, '.WebinarStage::SEATS.' people at a time; everyone else opens the link, watches in the browser, chats, reacts and raises a hand to come up and talk. You can send the same webinar to Facebook, YouTube and TikTok. Webinars of up to '.$pricing['freePeople'].' people are free. Bigger ones, up to '.$pricing['maxWebinarPeople'].' people, use credits, so you only pay for the webinars you actually run.',
            ],
        ];
    }

    /** @return array<int, array{q: string, a: string}> */
    /** "5 GB for 3 credits": the smallest storage pack on sale. */
    private static function smallestStoragePack(): string
    {
        $pack = collect(StorageBoosts::packs())->sortBy('mb')->first();

        return $pack ? $pack['label'].' for '.Credits::label($pack['credits']) : 'a few credits';
    }

    private function pricingFaqs(): array
    {
        $starter = Plans::get('starter');
        $pricing = Credits::pricing();
        $free = $pricing['freePeople'];
        $tiers = Credits::tierTable();
        $tierText = implode(', ', array_map(fn (array $tier) => Plans::money($tier['price']).' each '.($tier['to'] ? 'for '.number_format($tier['from']).'–'.number_format($tier['to']) : 'from '.number_format($tier['from'])), $tiers));
        $example = Credits::estimate(200, 60, webinar: true);

        return [
            [
                'q' => 'What is a credit?',
                'a' => '1 credit = 1 person for 1 hour in a meeting of more than '.$free.' people, or '.$pricing['viewersPerCredit'].' viewers for 1 hour in a webinar of more than '.$free.'. We count each person by the second, and only while more than '.$free.' people are in. A 1-hour webinar with 200 people uses '.$example.' credits ('.Plans::money(Credits::priceFor($example)).').',
            ],
            [
                'q' => 'Are meetings of up to '.$free.' people really unlimited?',
                'a' => 'Yes. On '.$starter['name'].', meetings and webinars of up to '.$free.' people never use credits. Hold as many as you like, each up to '.Plans::minutesLabel($starter['maxMeetingMinutes']).' long.',
            ],
            [
                'q' => 'How much do credits cost?',
                'a' => 'Credits get cheaper the more you buy: '.$tierText.'. The smallest purchase is '.Credits::label($pricing['min']).' ('.Plans::money(Credits::priceFor($pricing['min'])).'), and you can buy up to '.Credits::label($pricing['max']).' at a time.',
            ],
            [
                'q' => 'Do credits expire?',
                'a' => 'Credits last '.Credits::validityLabel().' from the day you buy them. We always use the credits that expire first, and you can see each batch and its end date on your Billing page.',
            ],
            [
                'q' => 'Who can buy credits?',
                'a' => 'Anyone with a paid plan ('.$starter['name'].' or higher). If your plan ends, your credits stay until they expire, but your rooms go back to '.$starter['maxParticipants'].' people until you renew.',
            ],
            [
                'q' => 'What happens if I run out of credits during a meeting?',
                'a' => 'The host sees the credits left during the meeting and gets a warning about 10 minutes before they run out. When they reach zero there is a 5-minute grace period: buy more and the meeting carries on, or it ends for everyone.',
            ],
            [
                'q' => 'How much storage do I get?',
                'a' => Plans::get('free')['name'].' has '.Plans::storageLabel(Plans::get('free')['storageMb']).' and '.$starter['name'].' '.Plans::storageLabel($starter['storageMb']).', for the pictures, videos, music, logos and slides in your Studio library and the files shared in your meetings. Recordings do not count: they are saved on your own computer. On '.$starter['name'].' you can add a storage pack with credits whenever you need more, starting at '.self::smallestStoragePack().'. A pack lasts 30 days, and renews from your credits only if you ask it to.',
            ],
            [
                'q' => 'Does my plan renew automatically?',
                'a' => 'No. You pay for one month or one year with GCash or PayPal. When it ends, your account goes back to Free, so you are never charged by surprise. Renew any time from Billing.',
            ],
            [
                'q' => 'How does paying with GCash work?',
                'a' => 'At checkout you send the amount to our GCash account, then upload the receipt and the reference number. Most payments are confirmed automatically. A few go to a person for review, and you can see the status on your payment page.',
            ],
            [
                'q' => 'Can I get a refund?',
                'a' => 'Unused credits can be refunded if you ask within 7 days of buying them; credits you have used cannot. For plans, contact us within 7 days of paying. Our refund policy page has the details.',
            ],
        ];
    }

    /** @return array<int, array{q: string, a: string}> */
    private function studioFaqs(): array
    {
        return [
            [
                'q' => 'Can Meetly replace OBS?',
                'a' => 'For meetings, shows, classes and webinars, yes. The Live Studio has scenes with cut and fade transitions, sources you place anywhere on the stage (cameras, screens, images, logos, text and video clips), layers and an audio mixer. It all runs inside the meeting in your browser, so there is nothing to install and no virtual camera to set up.',
            ],
            [
                'q' => 'Does the recording include the studio?',
                'a' => 'Yes. The recording is the host\'s stage, exactly what everyone sees: the scene, every source and overlay, lower thirds and effects, plus the audio mix of every voice, music, video clip and sound effect.',
            ],
            [
                'q' => 'Where is my recording saved?',
                'a' => 'On your own computer. In Chrome or Edge you choose a folder before you press Record, and the MP4 is written there as it records; other browsers download the file when you stop. Meetly does not upload it or keep a copy. Your Recordings page lists each one with its meeting, date and length, so you can tell which file is which.',
            ],
            [
                'q' => 'Can I add more microphones or cameras?',
                'a' => 'Yes. Add extra cameras from your device as sources, and extra audio inputs to the mixer. Each channel has its own fader, mute button and live level meter.',
            ],
            [
                'q' => 'Is the Live Studio included on the Free plan?',
                'a' => 'Yes. The Live Studio and recording come with every plan, including Free. On Free, recordings carry a small Meetly mark.',
            ],
            [
                'q' => 'What happens if my browser crashes while recording?',
                'a' => 'The recording is saved to your device as it happens, so a crash or a closed tab loses only a few seconds. You can finish saving the file when you come back.',
            ],
        ];
    }

    /**
     * Competitor facts here were checked on the competitors' own sites on 8 December 2026
     * (sources listed on the compare page, resources/views/marketing/compare.blade.php).
     *
     * @return array<int, array{q: string, a: string}>
     */
    private function compareFaqs(): array
    {
        $starter = Plans::get('starter');
        $pricing = Credits::pricing();

        return [
            [
                'q' => 'Is Meetly cheaper than Zoom?',
                'a' => 'For small groups, usually yes. Meetly '.$starter['name'].' costs '.Plans::money($starter['price']).' a month for meetings of up to '.$starter['maxParticipants'].' people, priced in pesos. Zoom Pro was listed at US$16.99 per user per month (billed monthly) when we checked on 8 December 2026. Zoom Pro allows 100 participants, so for bigger groups compare it with '.$starter['name'].' plus credits.',
            ],
            [
                'q' => 'Do I pay a monthly fee for webinars?',
                'a' => 'No. Webinars come with '.$starter['name'].'. Up to '.$pricing['freePeople'].' people is free, and bigger webinars use credits you buy only when you need them. Zoom sells webinars as a separate plan, listed from US$89 a month (billed monthly) when we checked on 8 December 2026.',
            ],
            [
                'q' => 'Can I use Meetly instead of Google Meet or Microsoft Teams?',
                'a' => 'Yes, for meetings, classes, coaching, webinars and shows. If your organisation lives in Google Workspace or Microsoft 365 and needs their calendars, files and admin tools, those suites may suit you better.',
            ],
            [
                'q' => 'Why not just use Messenger for group calls?',
                'a' => 'Messenger is great for quick, free calls with friends and family. Meetly adds what Messenger does not document: recording, a live studio, webinars, a whiteboard, and a meeting link guests can open in a browser without an account.',
            ],
        ];
    }
}
