<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The meeting room's live API (/api/meet/v1): every person polls about once a second.
        RateLimiter::for('meet', fn (Request $request) => Limit::perMinute(600)
            ->by('meet|'.$request->ip().'|'.substr((string) $request->header('X-Meet-Peer'), 0, 36)));
    }
}
