<?php

namespace Tests\Feature\Marketing;

use App\Http\Controllers\SitemapController;
use Tests\TestCase;

class SitemapTest extends TestCase
{
    public function test_the_sitemap_lists_every_public_page(): void
    {
        $response = $this->get(route('sitemap'))->assertOk();

        $this->assertStringStartsWith('application/xml', $response->headers->get('Content-Type'));

        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml, 'The sitemap must be valid XML.');
        $xml->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $locations = array_map('strval', $xml->xpath('//s:url/s:loc'));

        foreach (array_keys(SitemapController::PAGES) as $routeName) {
            $this->assertContains(route($routeName), $locations, "The sitemap is missing {$routeName}.");
        }
        foreach (['home', 'features', 'studio', 'pricing', 'compare', 'use-cases', 'about', 'contact', 'privacy', 'terms', 'refunds'] as $routeName) {
            $this->assertContains(route($routeName), $locations);
        }
        $this->assertCount(count(SitemapController::PAGES), $xml->xpath('//s:url/s:lastmod'));
    }

    public function test_robots_points_at_the_sitemap_and_keeps_private_areas_out(): void
    {
        $response = $this->get(route('robots'))->assertOk();

        $this->assertStringStartsWith('text/plain', $response->headers->get('Content-Type'));
        $response->assertSee('User-agent: *')
            ->assertSee('Sitemap: '.route('sitemap'))
            ->assertSee('Disallow: /dashboard')
            ->assertSee('Disallow: /pay/')
            ->assertSee('Disallow: /m/')
            ->assertSee('Disallow: /api/');
    }

    public function test_robots_follows_the_current_domain(): void
    {
        $this->get('https://meetly.example/robots.txt')
            ->assertOk()
            ->assertSee('Sitemap: https://meetly.example/sitemap.xml');
    }
}
