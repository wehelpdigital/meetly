<?php

namespace Tests\Feature\Marketing;

use App\Models\CloudApp;
use App\Models\User;
use App\Support\Plans;
use App\Support\WebinarTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MarketingPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Plans fall back to config/plans.php when DS AXIS is not linked.
        config(['meetly.mother.url' => null, 'meetly.mother.token' => null]);
        Http::preventStrayRequests();
    }

    /**
     * Every public page, with the JSON-LD types it must carry.
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function pages(): array
    {
        return [
            'home' => ['home', ['Organization', 'WebSite', 'SoftwareApplication', 'FAQPage']],
            'features' => ['features', ['BreadcrumbList', 'SoftwareApplication']],
            'live studio' => ['studio', ['BreadcrumbList', 'FAQPage']],
            'pricing' => ['pricing', ['BreadcrumbList', 'SoftwareApplication', 'FAQPage']],
            'compare' => ['compare', ['BreadcrumbList', 'FAQPage']],
            'use cases' => ['use-cases', ['BreadcrumbList']],
            'about' => ['about', ['BreadcrumbList']],
            'contact' => ['contact', ['BreadcrumbList']],
            'privacy' => ['privacy', ['BreadcrumbList']],
            'terms' => ['terms', ['BreadcrumbList']],
            'refunds' => ['refunds', ['BreadcrumbList']],
        ];
    }

    /** @return array<string, array{0: string}> every marketing page's route name */
    public static function pageRoutes(): array
    {
        return array_map(fn (array $page): array => [$page[0]], self::pages());
    }

    /**
     * @param  list<string>  $expectedTypes
     */
    #[DataProvider('pages')]
    public function test_each_page_renders_with_one_h1_a_canonical_and_valid_structured_data(string $routeName, array $expectedTypes): void
    {
        $response = $this->get(route($routeName))->assertOk();
        $html = $response->getContent();

        $this->assertSame(1, substr_count($html, '<h1'), 'A page must have exactly one h1.');
        $this->assertStringContainsString('<html lang="en-PH"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.route($routeName).'">', $html);
        $this->assertStringContainsString('<meta property="og:image"', $html);

        $types = $this->structuredDataTypes($response);
        foreach (array_merge(['Organization', 'WebSite'], $expectedTypes) as $type) {
            $this->assertContains($type, $types, "The page should describe a {$type} in JSON-LD.");
        }
    }

    #[DataProvider('pageRoutes')]
    public function test_each_page_has_a_short_unique_title_and_description(string $routeName): void
    {
        $html = $this->get(route($routeName))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<title>(.+?)<\/title>/', $html);
        preg_match('/<title>(.+?)<\/title>/', $html, $title);
        preg_match('/<meta name="description" content="([^"]*)">/', $html, $description);

        // search results show about 600px of a title, some 65 characters of ordinary text
        $this->assertLessThanOrEqual(65, mb_strlen(html_entity_decode($title[1])), 'Title is too long: '.$title[1]);
        $this->assertNotEmpty($description[1] ?? '');
        $this->assertLessThanOrEqual(155, mb_strlen(html_entity_decode($description[1])), 'Description is too long: '.$description[1]);
    }

    /**
     * Recordings are saved on the host's computer: no page may still promise AI
     * transcripts or summaries of recordings, editing a copy on Meetly, or share pages. (AI clips
     * came back in the video editor, working from the person's computer, and AI notes of live
     * meetings on 31 December 2026, made from what each browser writes down.)
     */
    #[DataProvider('pageRoutes')]
    public function test_no_page_promises_the_removed_recording_features(string $routeName): void
    {
        $text = strip_tags($this->get(route($routeName))->assertOk()->getContent());

        $this->assertDoesNotMatchRegularExpression('/AI transcri|transcribe|AI summar|highlight clips?|edit a copy|share pages?|share links?/i', $text);
    }

    public function test_titles_are_different_on_every_page(): void
    {
        $titles = collect(self::pages())->map(function (array $page): string {
            preg_match('/<title>(.+?)<\/title>/', $this->get(route($page[0]))->getContent(), $title);

            return $title[1];
        });

        $this->assertSame($titles->count(), $titles->unique()->count());
    }

    public function test_the_software_application_offers_match_the_plans_and_webinar_time(): void
    {
        $graph = $this->graph($this->get(route('pricing')));
        $app = collect($graph)->firstWhere('@type', 'SoftwareApplication');

        $this->assertNotNull($app);
        $offers = collect($app['offers']);
        $this->assertSame(['LemonJuice.io Free', 'LemonJuice.io Starter', 'LemonJuice.io webinar time'], $offers->pluck('name')->all());
        $this->assertSame([0.0, 199.0, 150.0], $offers->pluck('price')->map(fn ($price) => (float) $price)->all());
        $this->assertSame(['PHP'], $offers->pluck('priceCurrency')->unique()->values()->all());
        $this->assertStringContainsString('2 hours of webinars for up to 200 people', $offers->last()['description']);
    }

    public function test_the_pricing_page_shows_free_starter_webinar_time_and_storage(): void
    {
        $response = $this->get(route('pricing'))->assertOk();

        $response->assertSee('1-on-1 meetings')
            ->assertSee('600 minutes a month')
            ->assertSee('₱199')
            ->assertSee('₱1,990')
            ->assertSee('2 months free')
            ->assertSee('Up to 10 people')
            ->assertSee('Unlimited meetings')
            ->assertSee('No time limit')
            ->assertSee('id="webinar-time"', false)
            ->assertSee('₱150 for 2 hours')
            ->assertSee('id="storage"', false)
            ->assertSeeInOrder(['5 GB more', '₱7', 'GCash only', '20 GB more', '₱26', 'GCash only', '50 GB more', '₱65', '100 GB more', '₱129', '250 GB more', '₱322'])
            ->assertSee('GCash')
            ->assertSee('PayPal');

        // "BusinessApplication" is the schema.org category, not a plan.
        $this->assertDoesNotMatchRegularExpression('/\b(Pro|Business)\b(?!Application)/', strip_tags($response->getContent()));
    }

    public function test_both_plans_share_the_studio_and_only_the_paid_one_goes_live(): void
    {
        $response = $this->get(route('pricing'))->assertOk();

        $features = [
            'Live Studio & recording to your computer',
            'Video editor, video converter & sound editor',
            'Videos online with a link',
            'Your brand on join pages: logo & colours',
            'Join forms, reminders, attendance export & webhooks',
            'Booking pages that create meetings',
            'Contacts saved by themselves, with tags & each person’s timeline',
            'Webinars for up to 200 people, with webinar time (₱150 for 2 hours)',
        ];
        foreach ($features as $feature) {
            $this->assertSame(2, substr_count($response->getContent(), '<span>'.e($feature).'</span>'), $feature.' should be on both plan cards.');
        }
        $response->assertSee('Small LemonJuice mark on meetings, recordings & edited videos', false)
            ->assertSee('No LemonJuice mark on meetings, recordings or live streams')
            ->assertSee('Go live on Facebook, YouTube, TikTok & more, with their comments on screen', false)
            ->assertSee('No live streaming to Facebook, YouTube or TikTok')
            ->assertSee('Products on screen with links & comment codes', false)
            ->assertSee('Pre-recorded webinars that play by themselves')
            ->assertSee('Customer analytics: who came, stayed and clicked')
            ->assertSee('No customer analytics');

        // the table: pre-recorded webinars, live streaming, its comments, products, AI clips, breakout rooms (Free is
        // 1-on-1), AI notes and customer analytics are missing from Free only
        $this->assertSame(8, substr_count($response->getContent(), 'aria-label="Not included"'));
    }

    public function test_the_calculator_prices_webinars_by_time_and_not_by_viewers(): void
    {
        $this->get(route('pricing'))
            ->assertOk()
            ->assertSee('id="pricing-calc-hours"', false)
            ->assertSee('id="pricing-calc-webinars"', false)
            ->assertDontSee('id="pricing-calc-people"', false)
            ->assertSee('the price is the same for 20 people or 200')
            ->assertSee(route('register'), false);

        // Two webinars of 90 minutes to start with: two packs, an hour left.
        $html = $this->blade('<x-webinar-time.calculator :hours="1.5" :webinars="2" />');
        $html->assertSeeInOrder(['₱300', '3 hours', '4 hours', '1 hour']);
    }

    public function test_the_webinar_time_price_follows_the_price_list(): void
    {
        config(['plans.webinar.price' => 180, 'plans.webinar.hours' => 3]);
        $this->assertSame('₱180 for 3 hours', WebinarTime::offer());

        foreach (['home', 'features', 'pricing', 'compare', 'use-cases', 'terms'] as $page) {
            $this->get(route($page))->assertOk()->assertSee('₱180 for 3 hours')->assertDontSee('₱150 for 2 hours');
        }
    }

    /**
     * Credits became webinar time in December 2026: only the legal pages still say so, in one sentence each. AI credits
     * (the video editor's AI, since 30 December 2026) are another thing and may be named.
     */
    #[DataProvider('pageRoutes')]
    public function test_no_page_sells_credits_or_locks_features_to_a_paid_plan(string $routeName): void
    {
        $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($this->get(route($routeName))->assertOk()->getContent())));

        if (! in_array($routeName, ['terms', 'refunds'], true)) {
            $this->assertDoesNotMatchRegularExpression('/(?<!AI )\bcredits?\b(?! or debit card)/i', $text);
        }
        $this->assertDoesNotMatchRegularExpression('/LiveKit|paid plan unlocks|on a paid plan|every paid plan|up to 3 people|₱200 a month|₱200\/month/i', $text);
    }

    public function test_team_accounts_are_shown_only_while_they_are_on_sale(): void
    {
        $this->get(route('features'))->assertOk()->assertSee('id="teams"', false)->assertSee('₱349 a month for up to 10 members');
        $this->get(route('pricing'))->assertOk()->assertSee('Can my team work in one account?')->assertSee('Team accounts: up to 10 members in your account');
        $this->get(route('compare'))->assertOk()->assertSee('Your team in one account')->assertSee('10 people on Pro are US$169.90 a month');

        config(['plans.team_pack.enabled' => false]);

        $this->get(route('features'))->assertOk()->assertDontSee('id="teams"', false)->assertDontSee('href="#teams"', false);
        $this->get(route('pricing'))->assertOk()->assertDontSee('Can my team work in one account?')->assertDontSee('Team accounts:');
        $this->get(route('compare'))->assertOk()->assertDontSee('Your team in one account');
    }

    public function test_booking_pages_mention_google_calendar_once_it_is_set_up(): void
    {
        $this->get(route('features'))->assertOk()->assertDontSee('busy times in your Google Calendar');
        $this->get(route('pricing'))->assertOk()->assertDontSee('check your Google Calendar');

        CloudApp::factory()->create();

        $this->get(route('features'))->assertOk()->assertSee('busy times in your Google Calendar');
        $this->get(route('pricing'))->assertOk()->assertSee('Booking pages check your Google Calendar');
        $this->get(route('compare'))->assertOk()->assertSee('Connect Google Calendar to skip your busy times');
    }

    public function test_the_compare_page_is_honest_about_the_free_plan(): void
    {
        $this->get(route('compare'))
            ->assertOk()
            ->assertSee('1-on-1 meetings, 600 minutes a month')
            ->assertSee('Basic: up to 100 participants, 40 min per meeting')
            ->assertSee('let up to 100 people in')
            ->assertSee('24 hours; a webinar up to 8 hours')
            ->assertSee('<strong>Every plan</strong>: your logo and colours', false);
    }

    public function test_the_terms_explain_webinar_time_and_the_move_to_the_new_free_plan(): void
    {
        $this->get(route('terms'))
            ->assertOk()
            ->assertSee('Last updated: 28 December 2026')
            ->assertSee('id="webinar-time"', false)
            ->assertSee('1 credit = 8 minutes')
            ->assertSee('Accounts made before December 22, 2026')
            ->assertSee('until January 5, 2027');

        $this->get(route('refunds'))
            ->assertOk()
            ->assertSee('Webinar time you have not used can be refunded if you ask within 7 days of buying it');
    }

    public function test_the_privacy_policy_says_what_ai_clips_sends_and_to_whom(): void
    {
        $this->get(route('privacy'))
            ->assertOk()
            ->assertSee('Last updated: 31 December 2026')
            ->assertSee('id="ai-clips"', false)
            ->assertSee('the sound and the video stay there')
            ->assertSee('an AI app on their own computer (Ollama or LM Studio), which gets the words only')
            ->assertSee('A saved key is kept encrypted')
            ->assertSee('Anthropic and Google, only when you use AI clips');
    }

    public function test_the_privacy_policy_says_what_a_connected_google_calendar_shares(): void
    {
        $this->get(route('privacy'))
            ->assertOk()
            ->assertSee('id="calendar"', false)
            ->assertSee('it gets only the busy and free times, never what the events are')
            ->assertSee('no invitation is sent from Google')
            ->assertSee('including its Limited Use requirements');
    }

    public function test_the_privacy_policy_says_who_hears_what_people_say_while_ai_notes_are_on(): void
    {
        $this->get(route('privacy'))
            ->assertOk()
            ->assertSee('id="ai-notes"', false)
            ->assertSee('Everyone in it is told, and anyone can leave themselves out')
            ->assertSee('the browser maker\'s speech service (Google, Microsoft or Apple)', false)
            ->assertSee('until the owner deletes them on the meeting\'s page', false);
    }

    public function test_team_accounts_get_the_same_7_days_as_plans(): void
    {
        $this->get(route('refunds'))
            ->assertOk()
            ->assertSee('contact us within 7 days of your first paid plan')
            ->assertSee('The same 7 days apply to team accounts')
            ->assertSee('For team accounts, your members go back to their own accounts.');

        $this->get(route('pricing'))->assertOk()->assertSee('For plans and team accounts, contact us within 7 days of paying.');
    }

    public function test_the_refund_policy_covers_ai_credits_for_as_long_as_the_packs_last(): void
    {
        config(['plans.ai_pack.validDays' => 90]);

        $this->get(route('refunds'))
            ->assertOk()
            ->assertSee('Last updated: 31 December 2026')
            ->assertSee('buy more in packs that last 90 days')
            ->assertSee('AI credits you bought and have not used can be refunded if you ask within 7 days of buying them')
            ->assertSee('The AI credits that come with a plan each month')
            ->assertSee('Charges from your own AI provider when you use your own AI key');

        $this->get(route('pricing'))
            ->assertOk()
            ->assertSee('120 AI credits a month')
            ->assertSee('Unused webinar time and AI credits can be refunded');
    }

    public function test_no_page_sells_meetings_of_more_than_ten_people(): void
    {
        foreach (['home', 'features', 'pricing', 'compare', 'use-cases', 'terms', 'privacy'] as $page) {
            $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($this->get(route($page))->assertOk()->getContent())));

            $this->assertDoesNotMatchRegularExpression('/meetings? (and webinars )?of (up to )?(1[1-9]|[2-9]\d|\d{3})/i', $text, $page);
            $this->assertStringNotContainsStringIgnoringCase('large room', $text, $page);
            $this->assertStringNotContainsStringIgnoringCase('large-room', $text, $page);
        }
    }

    public function test_guests_choose_a_plan_by_registering(): void
    {
        $this->get(route('pricing'))
            ->assertOk()
            ->assertSee(route('register', ['plan' => 'starter']), false)
            ->assertDontSee(route('register', ['plan' => 'pro']), false)
            ->assertDontSee(route('register', ['plan' => 'business']), false);
    }

    public function test_the_home_and_features_pages_sell_webinars_and_the_studio(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('id="webinars"', false)
            ->assertSee('Replace OBS')
            ->assertSee(route('pricing').'#webinar-time', false);

        $this->get(route('features'))
            ->assertOk()
            ->assertSee('id="webinars"', false)
            ->assertSee('Meeting: everyone talks')
            ->assertSee('Webinar: a few talk, many watch')
            ->assertSee('id="streaming"', false)
            ->assertSee('A studio that replaces OBS')
            ->assertSee('Fun filters &amp; beauty', false);

        $this->get(route('studio'))
            ->assertOk()
            ->assertSee('id="replace-obs"', false)
            ->assertSee('Audio mixer')
            ->assertSee('Branding kit');
    }

    public function test_the_site_leads_with_create_everything_instead_of_zoom_style_meetings(): void
    {
        $tagline = 'Don’t create just a meeting. Create everything.';

        $home = $this->get(route('home'))->assertOk();
        $home->assertSee('<title>LemonJuice.io · '.$tagline.'</title>', false)
            ->assertSee('Don’t create just a meeting.')
            ->assertSee('Create everything.')
            ->assertSee('"slogan":"'.$tagline.'"', false);

        foreach (['home', 'features', 'about', 'use-cases', 'pricing', 'register'] as $routeName) {
            $this->get(route($routeName))->assertOk()
                ->assertDontSee('Zoom-style')
                ->assertDontSee('Better, cheaper, easier');
        }
    }

    public function test_signed_in_users_choose_a_plan_from_billing(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('pricing'))
            ->assertOk()
            ->assertSee(route('billing.index'), false)
            ->assertDontSee(route('register', ['plan' => 'starter']), false);
    }

    public function test_the_contact_form_posts_to_the_support_route_with_every_field(): void
    {
        $this->assertTrue(app('router')->has('contact.send'));

        $response = $this->get(route('contact'))->assertOk();

        $response->assertSee('action="'.route('contact.send').'"', false);
        foreach (['name', 'email', 'category', 'subject', 'message', 'website'] as $field) {
            $response->assertSee('name="'.$field.'"', false);
        }
        foreach (['technical', 'billing', 'account', 'sales', 'other'] as $category) {
            $response->assertSee('value="'.$category.'"', false);
        }
    }

    public function test_the_contact_page_prefills_a_signed_in_users_details(): void
    {
        $user = User::factory()->create(['name' => 'Maria Santos', 'email' => 'maria@example.com']);

        $this->actingAs($user)->get(route('contact'))
            ->assertOk()
            ->assertSee('value="Maria Santos"', false)
            ->assertSee('value="maria@example.com"', false);
    }

    public function test_the_compare_page_dates_and_sources_its_prices(): void
    {
        $this->get(route('compare'))
            ->assertOk()
            ->assertSee('List prices as checked in December 2026; competitors may change them')
            ->assertSee('Checked on 28 December 2026')
            ->assertSee('id="sources"', false)
            ->assertSee('zoom.com', false)
            ->assertSee('Webinars')
            ->assertSee('Built-in studio')
            ->assertSee('https://zoom.us/pricing/events', false);
    }

    /**
     * Controlling a shared screen (31 December 2026): the features page shows it, and the compare page gives
     * Zoom and Teams their due, sources each claim and says that the person sharing needs Windows.
     */
    public function test_the_site_shows_remote_control_and_compares_it_honestly(): void
    {
        $this->get(route('features'))
            ->assertOk()
            ->assertSee('id="remote"', false)
            ->assertSee('href="#remote"', false)
            ->assertSee('LemonJuice Remote Control, a small Windows app');

        $this->get(route('compare'))
            ->assertOk()
            ->assertSee('Control a shared screen')
            ->assertSee('Request or give remote control in the Zoom desktop app')
            ->assertSee('Chrome Remote Desktop, a separate app')
            ->assertSee('when they share from Windows')
            ->assertSee('sysparm_article=KB0065790', false)
            ->assertSee('present-content-in-microsoft-teams-meetings', false)
            ->assertSee('Can I control someone’s screen, like in Zoom?');
    }

    public function test_the_use_cases_page_has_its_anchors(): void
    {
        $response = $this->get(route('use-cases'))->assertOk();

        foreach (['teams', 'classes', 'coaches', 'freelancers', 'podcasts', 'communities', 'memorials', 'sellers'] as $anchor) {
            $response->assertSee('id="'.$anchor.'"', false);
        }
        $response->assertSee('Online wakes &amp; memorials', false)->assertSee('images/marketing/online-memorial-flowers.webp');
        $response->assertSee('Freelancers &amp; meetups', false)->assertSee('images/marketing/freelancer-client-call.webp');
    }

    public function test_marketing_images_exist_and_stay_small(): void
    {
        $files = glob(public_path('images/marketing/*.webp'));

        $this->assertNotEmpty($files);
        $this->assertLessThan(3 * 1024 * 1024, array_sum(array_map('filesize', $files)));
        $this->assertFileExists(public_path('images/auth/side.webp'));
        foreach (array_keys(config('image-credits.images')) as $file) {
            $this->assertFileExists(public_path($file));
        }
    }

    /**
     * Every @type in the page's JSON-LD blocks; fails if a block does not parse.
     *
     * @return list<string>
     */
    private function structuredDataTypes(TestResponse $response): array
    {
        return collect($this->graph($response))->pluck('@type')->flatten()->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function graph(TestResponse $response): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $response->getContent(), $blocks);
        $this->assertNotEmpty($blocks[1], 'The page has no JSON-LD.');

        $nodes = [];
        foreach ($blocks[1] as $json) {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $nodes = array_merge($nodes, $data['@graph'] ?? [$data]);
        }

        return $nodes;
    }
}
