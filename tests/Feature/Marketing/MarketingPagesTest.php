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

    #[DataProvider('pages')]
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

    public function test_titles_are_different_on_every_page(): void
    {
        $titles = collect(self::pages())->map(function (array $page): string {
            preg_match('/<title>(.+?)<\/title>/', $this->get(route($page[0]))->getContent(), $title);

            return $title[1];
        });

        $this->assertSame($titles->count(), $titles->unique()->count());
    }

    public function test_the_software_application_offers_match_the_plans(): void
    {
        $graph = $this->graph($this->get(route('pricing')));
        $app = collect($graph)->firstWhere('@type', 'SoftwareApplication');

        $this->assertNotNull($app);
        $prices = collect($app['offers'])->pluck('price')->map(fn ($price) => (float) $price)->all();
        $this->assertContains((float) Plans::get('starter')['price'], $prices);
        $this->assertSame('PHP', $app['offers'][0]['priceCurrency']);
    }

    public function test_the_pricing_page_shows_every_plan_and_the_hour_pack(): void
    {
        $response = $this->get(route('pricing'))->assertOk();

        foreach (Plans::all() as $plan) {
            if ($plan['active']) {
                $response->assertSee($plan['name']);
            }
        }
        $response->assertSee(Plans::money(Plans::get('starter')['price']))
            ->assertSee('+'.Plans::hourPack()['hours'].' hours')
            ->assertSee('GCash')
            ->assertSee('PayPal');
    }

    public function test_guests_choose_a_plan_by_registering(): void
    {
        $this->get(route('pricing'))
            ->assertOk()
            ->assertSee(route('register', ['plan' => 'starter']), false)
            ->assertSee(route('register', ['plan' => 'pro']), false);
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
            ->assertSee('id="sources"', false)
            ->assertSee('zoom.com', false);
    }

    public function test_the_use_cases_page_has_its_anchors(): void
    {
        $response = $this->get(route('use-cases'))->assertOk();

        foreach (['teams', 'classes', 'coaches', 'podcasts'] as $anchor) {
            $response->assertSee('id="'.$anchor.'"', false);
        }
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
