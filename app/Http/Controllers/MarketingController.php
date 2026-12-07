<?php

namespace App\Http\Controllers;

use App\Models\SupportTicket;
use App\Support\Plans;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

/**
 * The public site: home, product pages, pricing, compare, use cases and the
 * company/legal pages. Prices and limits always come from the live plan
 * catalogue (Plans), so a change in DS AXIS shows up here without a deploy.
 */
class MarketingController extends Controller
{
    public function home(): View
    {
        $faqs = $this->homeFaqs();

        return view('marketing.home', [
            'plans' => Plans::all(),
            'faqs' => $faqs,
            'schema' => [$this->softwareApplication(), $this->faqPage($faqs, route('home'))],
        ]);
    }

    public function features(): View
    {
        return view('marketing.features', [
            'plans' => Plans::all(),
            'schema' => [$this->softwareApplication(), $this->breadcrumbs(['Features' => route('features')])],
        ]);
    }

    public function studio(): View
    {
        $faqs = $this->studioFaqs();

        return view('marketing.studio', [
            'plans' => Plans::all(),
            'faqs' => $faqs,
            'schema' => [
                $this->breadcrumbs(['Live Studio' => route('studio')]),
                $this->faqPage($faqs, route('studio')),
            ],
        ]);
    }

    public function pricing(): View
    {
        $plans = Plans::all();
        $faqs = $this->pricingFaqs();

        return view('marketing.pricing', [
            'plans' => $plans,
            'hourPack' => Plans::hourPack(),
            'hourPackPlans' => array_values(array_intersect_key($plans, array_flip((array) config('plans.hour_pack_plans')))),
            'standardMax' => (int) config('plans.standard_room_max', 10),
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
            'plans' => Plans::all(),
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
            'plans' => Plans::all(),
            'schema' => [$this->breadcrumbs(['Use cases' => route('use-cases')])],
        ]);
    }

    public function about(): View
    {
        return view('marketing.about', [
            'plans' => Plans::all(),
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
            'plans' => Plans::all(),
            'hourPack' => Plans::hourPack(),
            'supportEmail' => Plans::payments()['supportEmail'] ?? config('meetly.support_email'),
            'updated' => '7 December 2026',
            'schema' => [$this->breadcrumbs([$label => route($page)])],
        ]);
    }

    /**
     * Meetly as a web app, with one offer per plan someone can pick (prices from Plans).
     *
     * @return array<string, mixed>
     */
    private function softwareApplication(): array
    {
        $offers = [];
        foreach (Plans::all() as $plan) {
            if (! $plan['active']) {
                continue;
            }
            $offers[] = [
                '@type' => 'Offer',
                'name' => 'Meetly '.$plan['name'],
                'description' => 'Meetings of up to '.$plan['maxParticipants'].' people'.($plan['price'] > 0 ? ', billed monthly' : ', free forever'),
                'price' => number_format($plan['price'], 2, '.', ''),
                'priceCurrency' => 'PHP',
                'url' => route('pricing'),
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
            'description' => 'Video meeting app for the Philippines with a live studio, browser recording, a built-in editor, AI transcripts and highlight clips. Prices in pesos; pay with GCash or PayPal.',
            'featureList' => [
                'HD video meetings in the browser',
                'Live Studio: layouts, backgrounds and blur, frames, lower thirds, banners, soundboard, music, falling effects, Philippine occasion packs, hot-seat timer',
                'Screen sharing, chat, reactions, live captions and a lobby',
                'Recording in the browser',
                'Built-in editor: split, move, trim, cut, blur faces or screens, mute parts',
                'AI transcripts and highlight clips',
                'Share pages for recordings',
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
        $plans = Plans::all();
        $free = $plans['free'];
        $starter = $plans['starter'];
        $top = $plans['business'];

        return [
            [
                'q' => 'Is Meetly a good Zoom alternative in the Philippines?',
                'a' => 'Yes. Meetly gives you Zoom-style video meetings in your browser, with prices in pesos and payment by GCash or PayPal. Every plan also includes a Live Studio, browser recording and a built-in editor. Zoom still offers things Meetly does not, such as very large webinars and phone dial-in. Our compare page lists both sides.',
            ],
            [
                'q' => 'Is Meetly free?',
                'a' => 'Yes. The Free plan lets you host meetings of up to '.$free['maxParticipants'].' people, each up to '.Plans::minutesLabel($free['maxMeetingMinutes']).' long, with no card needed. Starter costs '.Plans::money($starter['price']).' a month for meetings of up to '.$starter['maxParticipants'].' people.',
            ],
            [
                'q' => 'Do my guests need an account or an app?',
                'a' => 'No. Guests join from your meeting link in a modern browser (Chrome, Edge, Safari or Firefox) on a phone, tablet or computer. Only the host needs a Meetly account.',
            ],
            [
                'q' => 'How do I pay?',
                'a' => 'With GCash or PayPal. Pick a plan for a month or a year and pay once. Nothing renews by itself: when a paid plan ends, your account goes back to Free.',
            ],
            [
                'q' => 'Can I record and edit my meetings?',
                'a' => 'Yes. The host records the meeting in the browser, exactly as everyone sees it, studio effects included. Then you can split, move, trim and cut it, blur faces or screens, and mute parts in the built-in editor. When you are done, share it on its own page.',
            ],
            [
                'q' => 'How many people can join a meeting?',
                'a' => 'Free: up to '.$free['maxParticipants'].'. Starter: up to '.$starter['maxParticipants'].'. Pro: up to '.$plans['pro']['maxParticipants'].'. Business: up to '.$top['maxParticipants'].'. Meetings of more than '.config('plans.standard_room_max', 10).' people use large-room hours, which come with Pro and Business.',
            ],
        ];
    }

    /** @return array<int, array{q: string, a: string}> */
    private function pricingFaqs(): array
    {
        $plans = Plans::all();
        $pack = Plans::hourPack();
        $standardMax = (int) config('plans.standard_room_max', 10);

        return [
            [
                'q' => 'What are large-room hours?',
                'a' => 'Meetings of '.($standardMax + 1).' or more people run on our large-room servers. They are measured in attendee-hours: people × hours. A 1-hour meeting with 30 people uses 30 large-room hours. Pro includes '.intdiv($plans['pro']['largeRoomMinutes'], 60).' hours a month and Business includes '.intdiv($plans['business']['largeRoomMinutes'], 60).'.',
            ],
            [
                'q' => 'Are meetings of up to '.$standardMax.' people really unlimited?',
                'a' => 'Yes. On every paid plan, meetings of up to '.$standardMax.' people never use large-room hours. Hold as many as you like, each up to your plan\'s meeting length.',
            ],
            [
                'q' => 'What happens if I run out of large-room hours?',
                'a' => 'You can still hold standard meetings of up to '.$standardMax.' people. To keep hosting bigger meetings, buy an hour pack: +'.$pack['hours'].' large-room hours for '.Plans::money($pack['price']).', valid for '.$pack['validDays'].' days. Your included hours also refill at the start of each monthly cycle.',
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
                'q' => 'Can I change plans later?',
                'a' => 'Yes. Buying more time on the same plan extends it from its current end date. Switching to a different plan starts it right away, and the unused days of your old plan are added to the new one as extra days.',
            ],
            [
                'q' => 'Do you offer refunds?',
                'a' => 'If something is wrong with a payment or the service does not work for you, contact us within 7 days of paying. Our refund policy page has the details.',
            ],
        ];
    }

    /** @return array<int, array{q: string, a: string}> */
    private function studioFaqs(): array
    {
        return [
            [
                'q' => 'Do I need OBS or other streaming software?',
                'a' => 'No. The Live Studio runs inside the meeting in your browser. Layouts, lower thirds, banners, music and effects are all built in.',
            ],
            [
                'q' => 'Does the recording include the studio effects?',
                'a' => 'Yes. The recording is the host\'s stage, exactly what everyone sees: the layout, lower thirds, frames and effects, plus every voice, music and sound effect.',
            ],
            [
                'q' => 'Is the Live Studio included on the Free plan?',
                'a' => 'Yes. The Live Studio and the editor come with every plan, including Free. On Free, recordings carry a small Meetly watermark.',
            ],
            [
                'q' => 'What happens if my browser crashes while recording?',
                'a' => 'The recording is saved to your device as it happens, so a crash or a closed tab loses only a few seconds. You can finish saving the file when you come back.',
            ],
        ];
    }

    /** @return array<int, array{q: string, a: string}> */
    private function compareFaqs(): array
    {
        return [
            [
                'q' => 'Is Meetly cheaper than Zoom?',
                'a' => 'For small groups, usually yes. Meetly Starter costs '.Plans::money(Plans::get('starter')['price']).' a month for meetings of up to '.Plans::get('starter')['maxParticipants'].' people, priced in pesos. Zoom Pro was listed at US$16.99 per user per month (billed monthly) when we checked in December 2026. Zoom Pro allows 100 participants, so compare it with the Meetly plan that fits your group.',
            ],
            [
                'q' => 'Can I use Meetly instead of Google Meet or Microsoft Teams?',
                'a' => 'Yes, for meetings, classes, coaching and shows. If your organisation lives in Google Workspace or Microsoft 365 and needs their calendars, files and admin tools, those suites may suit you better.',
            ],
            [
                'q' => 'Why not just use Messenger for group calls?',
                'a' => 'Messenger is great for quick, free calls with friends and family. Meetly adds what Messenger does not document: recording, a built-in editor, transcripts, a live studio, and a meeting link guests can open in a browser without an account.',
            ],
        ];
    }
}
