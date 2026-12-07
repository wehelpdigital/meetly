<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/** sitemap.xml and robots.txt for whatever domain the app runs on. */
class SitemapController extends Controller
{
    /** Public pages: route name => [view, change frequency, priority]. */
    public const PAGES = [
        'home' => ['marketing.home', 'weekly', '1.0'],
        'features' => ['marketing.features', 'monthly', '0.9'],
        'studio' => ['marketing.studio', 'monthly', '0.9'],
        'pricing' => ['marketing.pricing', 'weekly', '0.9'],
        'compare' => ['marketing.compare', 'monthly', '0.8'],
        'use-cases' => ['marketing.use-cases', 'monthly', '0.8'],
        'about' => ['marketing.about', 'yearly', '0.5'],
        'contact' => ['marketing.contact', 'yearly', '0.5'],
        'privacy' => ['marketing.privacy', 'yearly', '0.3'],
        'terms' => ['marketing.terms', 'yearly', '0.3'],
        'refunds' => ['marketing.refunds', 'yearly', '0.3'],
    ];

    public function sitemap(): Response
    {
        $urls = [];
        foreach (self::PAGES as $name => [$view, $frequency, $priority]) {
            $file = resource_path('views/'.str_replace('.', '/', $view).'.blade.php');
            $urls[] = [
                'loc' => route($name),
                'lastmod' => date('Y-m-d', is_file($file) ? (int) filemtime($file) : time()),
                'changefreq' => $frequency,
                'priority' => $priority,
            ];
        }

        return response()
            ->view('marketing.sitemap', ['urls' => $urls])
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    public function robots(): Response
    {
        $lines = [
            'User-agent: *',
            'Allow: /',
            'Disallow: /dashboard',
            'Disallow: /pay/',
            'Disallow: /m/',
            'Disallow: /api/',
            '',
            'Sitemap: '.route('sitemap'),
            '',
        ];

        return response(implode("\n", $lines), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
