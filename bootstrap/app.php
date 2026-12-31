<?php

use App\Http\Middleware\ActInTeam;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\NoIndex;
use App\Http\Middleware\TouchLastSeen;
use App\Http\Middleware\VerifyAxisSignature;
use App\Support\Theme;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->alias([
            'noindex' => NoIndex::class,
            'axis.signed' => VerifyAxisSignature::class,
            'admin' => EnsureUserIsAdmin::class,
        ]);
        // team accounts: someone who switched to a team works in its owner's account (App\Http\Middleware\ActInTeam)
        $middleware->web(append: [TouchLastSeen::class, ActInTeam::class]);
        // a meeting's join form inside a frame on another website gets no session cookie, so no CSRF token to check
        $middleware->validateCsrfTokens(except: ['embed/m/*/register']);
        // light, dark or system (App\Support\Theme): the page's own script reads and writes it
        $middleware->encryptCookies(except: [Theme::COOKIE]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
