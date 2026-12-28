<?php

use App\Http\Controllers\MarketingController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\ThemeController;
use Illuminate\Support\Facades\Route;

/*
 * The public site (owned by the marketing build). Route NAMES are fixed —
 * the app shell, auth pages and e-mails link to them:
 *
 *   home  features  studio  pricing  compare  use-cases  about  contact
 *   privacy  terms  refunds  sitemap  robots
 *
 * The contact form posts to route('contact.send') (owned by the app area).
 */
Route::controller(MarketingController::class)->group(function () {
    Route::get('/', 'home')->name('home');
    Route::get('/features', 'features')->name('features');
    Route::get('/live-studio', 'studio')->name('studio');
    Route::get('/pricing', 'pricing')->name('pricing');
    Route::get('/compare', 'compare')->name('compare');
    Route::get('/use-cases', 'useCases')->name('use-cases');
    Route::get('/about', 'about')->name('about');
    Route::get('/contact', 'contact')->name('contact');
    Route::get('/privacy', 'privacy')->name('privacy');
    Route::get('/terms', 'terms')->name('terms');
    Route::get('/refunds', 'refunds')->name('refunds');
});

Route::get('/sitemap.xml', [SitemapController::class, 'sitemap'])->name('sitemap');
Route::get('/robots.txt', [SitemapController::class, 'robots'])->name('robots');

// Light, dark or system, from the site's sun/moon button, the account menu and Settings › Appearance (signed in or not)
Route::post('/theme', ThemeController::class)->middleware('throttle:30,1')->name('theme.update');

// LemonJuice Streamer's old download address. Kaspersky's web check blocks it, so the app is now offered
// from downloads/windows/ (config meetly.streaming.app_file); links saved earlier still get the app.
Route::permanentRedirect('/downloads/MeetlyStreamer.exe', '/'.config('meetly.streaming.app_file'));
