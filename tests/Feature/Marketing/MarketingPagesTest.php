<?php

namespace Tests\Feature\Marketing;

use App\Models\User;
use App\Support\Plans;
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

        $this->assertLessThanOrEqual(60, mb_strlen(html_entity_decode($title[1])), 'Title is too long: '.$title[1]);
        $this->assertNotEmpty($description[1] ?? '');
        $this->assertLessThanOrEqual(155, mb_strlen(html_entity_decode($description[1])), 'Description is too long: '.$description[1]);
    }

    /**
     * Recordings are saved on the host's computer: no page may still promise the
     * editor, AI transcripts, summaries or clips, or share pages.
     */
    #[DataProvider('pageRoutes')]
    public function test_no_page_promises_the_removed_recording_features(string $routeName): void
    {
        $text = strip_tags($this->get(route($routeName))->assertOk()->getContent());

        $this->assertDoesNotMatchRegularExpression('/AI transcri|transcribe|AI summar|AI (clips|notes)|highlight clips?|built-in (video )?editor|edit a copy|share pages?|share links?/i', $text);
    }

    public function test_titles_are_different_on_every_page(): void
    {
        $titles = collect(self::pages())->map(function (array $page): string {
            preg_match('/<title>(.+?)<\/title>/', $this->get(route($page[0]))->getContent(), $title);

            return $title[1];
        });

        $this->assertSame($titles->count(), $titles->unique()->count());
    }

    public function test_the_software_application_offers_match_the_plans_and_credits(): void
    {
        $graph = $this->graph($this->get(route('pricing')));
        $app = collect($graph)->firstWhere('@type', 'SoftwareApplication');

        $this->assertNotNull($app);
        $offers = collect($app['offers']);
        $prices = $offers->pluck('price')->filter()->map(fn ($price) => (float) $price)->all();
        $this->assertContains((float) Plans::get('starter')['price'], $prices);
        $this->assertSame('PHP', $app['offers'][0]['priceCurrency']);
        $this->assertNull($offers->firstWhere('name', 'Meetly Pro'));
        $this->assertNull($offers->firstWhere('name', 'Meetly Business'));

        $credits = $offers->firstWhere('name', 'Meetly credits');
        $this->assertNotNull($credits);
        $unitPrices = collect($credits['priceSpecification'])->pluck('price')->map(fn ($price) => (float) $price)->all();
        $this->assertSame([10.0, 9.0, 8.0], $unitPrices);
    }

    public function test_the_pricing_page_shows_free_starter_and_the_credits_calculator(): void
    {
        $response = $this->get(route('pricing'))->assertOk();

        $response->assertSee(Plans::get('free')['name'])
            ->assertSee(Plans::get('starter')['name'])
            ->assertSee(Plans::money(Plans::get('starter')['price']))
            ->assertSee('id="pricing-calc-people"', false)
            ->assertSee('id="pricing-calc-hours"', false)
            ->assertSee('id="credits"', false)
            ->assertSee('1 credit = 10 viewers for 1 hour')
            ->assertDontSee('1 credit = 1 person')
            ->assertSee(Plans::money(10))
            ->assertSee(Plans::money(9))
            ->assertSee(Plans::money(8))
            ->assertSee('GCash')
            ->assertSee('PayPal')
            ->assertDontSee('Upgrade to Pro')
            ->assertDontSee('hour pack')
            ->assertDontSee('large-room hours');

        // "BusinessApplication" is the schema.org category, not a plan.
        $this->assertDoesNotMatchRegularExpression('/\b(Pro|Business)\b(?!Application)/', strip_tags($response->getContent()));
    }

    public function test_the_pricing_page_prices_a_webinar_by_its_viewers(): void
    {
        config(['plans.credits.viewersPerCredit' => 10, 'plans.credits.maxWebinarPeople' => 200]);

        $this->get(route('pricing'))
            ->assertOk()
            ->assertSee('200 people watching for an hour use 20 credits.')
            ->assertSee('A webinar for 200');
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
            ->assertSee(route('pricing').'#credits', false);

        $this->get(route('features'))
            ->assertOk()
            ->assertSee('id="webinars"', false)
            ->assertSee('A studio that replaces OBS')
            ->assertSee('Fun filters &amp; beauty', false);

        $this->get(route('studio'))
            ->assertOk()
            ->assertSee('id="replace-obs"', false)
            ->assertSee('Audio mixer')
            ->assertSee('Branding kit');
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
            ->assertSee('Checked on 8 December 2026')
            ->assertSee('id="sources"', false)
            ->assertSee('zoom.com', false)
            ->assertSee('Webinars')
            ->assertSee('Built-in studio')
            ->assertSee('https://zoom.us/pricing/events', false);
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
