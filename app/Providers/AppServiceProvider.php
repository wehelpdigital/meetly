<?php

namespace App\Providers;

use App\Mail\Transport\ResendApiTransport;
use App\Services\Crm\CrmTracker;
use App\Services\Streaming\LivesAhead;
use App\Services\Teams\TeamContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // who is really signed in while they work in a team (one per request: ActInTeam fills it)
        $this->app->scoped(TeamContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The meeting room's live API (/api/meet/v1): every person polls about once a second.
        RateLimiter::for('meet', fn (Request $request) => Limit::perMinute(600)
            ->by('meet|'.$request->ip().'|'.substr((string) $request->header('X-Meet-Peer'), 0, 36)));

        // E-mail through Resend's API without its package: MAIL_MAILER=resend and RESEND_API_KEY turn it on.
        Mail::extend('resend', fn (array $config) => new ResendApiTransport((string) ($config['key'] ?? config('services.resend.key'))));

        // The meeting and webinar forms' live videos made ahead on Facebook and YouTube: the account's Pages and channels.
        View::composer('meet.partials.room-form-lives', fn ($view) => $view->with(LivesAhead::formData(auth()->user())));

        // The host's contacts: product clicks and codes, poll answers, questions, chat and certificates become activities.
        CrmTracker::listen();
    }
}
