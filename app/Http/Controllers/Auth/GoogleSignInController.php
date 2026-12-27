<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Account\GoogleSignIn;
use App\Services\Account\SignIn;
use App\Support\Plans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

/**
 * Sign in with Google (GoogleSignIn), from the log-in and sign-up pages:
 *
 *   redirect  GET  /auth/google            to Google (a state against forged returns)
 *   callback  GET  /auth/google/callback   back from Google (auth.google.callback: the address added in Google's project)
 *   link      GET|POST /auth/google/link   an account with that e-mail exists: its password, once, links it
 *
 * Then the two-step code when it is on (SignIn). A new account starts on Free; a plan picked on the sign-up
 * page (signup.plan) goes on to checkout, as after a sign-up with a password.
 */
class GoogleSignInController extends Controller
{
    private const LINK = 'google.link';

    public function __construct(private GoogleSignIn $google) {}

    public function redirect(Request $request): RedirectResponse
    {
        $app = GoogleSignIn::app();
        if (! $app) {
            return redirect()->route('login')->withErrors(['email' => 'Signing in with Google is not available just now. Use your e-mail and password.']);
        }
        $state = Str::random(40);
        $request->session()->put('google.state', $state);
        $request->session()->put('google.remember', $request->boolean('remember', true));

        return redirect()->away($this->google->redirectUrl($app, $state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $state = $request->session()->pull('google.state');
        $remember = (bool) $request->session()->pull('google.remember', true);
        $app = GoogleSignIn::app();
        if (! $app) {
            return $this->fail('Signing in with Google is not available just now. Use your e-mail and password.');
        }
        if (! is_string($state) || ! is_string($request->query('state')) || ! hash_equals($state, $request->query('state'))) {
            return $this->fail('That Google sign-in had run out. Try again.');
        }
        if ($request->query('error') || ! is_string($request->query('code'))) {
            return $this->fail($request->query('error') === 'access_denied' ? 'You cancelled signing in with Google.' : 'Google did not finish the sign-in. Try again.');
        }

        try {
            $person = $this->google->person($app, $request->query('code'));
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        $user = $this->google->linked($person['sub']);
        if ($user) {
            return SignIn::complete($request, $user, $remember, 'google');
        }

        $same = $this->google->sameEmail($person['email']);
        if ($same) {
            $request->session()->put(self::LINK, ['user' => $same->id, 'sub' => $person['sub'], 'remember' => $remember, 'at' => now()->getTimestamp()]);

            return redirect()->route('auth.google.link');
        }

        $user = $this->google->create($person);
        $plan = $request->session()->pull('signup.plan');
        if ($plan && Plans::exists($plan)) {
            return SignIn::complete($request, $user, true, 'google', route('billing.index', ['plan' => $plan]).'#plans');
        }

        return SignIn::complete($request, $user, true, 'google', route('dashboard'))
            ->with('success', 'Welcome to LemonJuice, '.$user->firstName().'! Start your first meeting in one click.');
    }

    public function showLink(Request $request): View|RedirectResponse
    {
        $user = $this->linkingUser($request);
        if (! $user) {
            return $this->fail('Please sign in with Google again.');
        }

        return view('auth.google-link', ['email' => $user->email]);
    }

    public function link(Request $request): RedirectResponse
    {
        $user = $this->linkingUser($request);
        if (! $user) {
            return $this->fail('Please sign in with Google again.');
        }
        $request->validate(['password' => ['required', 'string']]);

        $limit = 'google-link:'.$user->id;
        if (RateLimiter::tooManyAttempts($limit, 5)) {
            $request->session()->forget(self::LINK);

            return $this->fail('Too many wrong passwords. Try again in a few minutes, or reset your password.');
        }
        if (! Hash::check((string) $request->input('password'), (string) $user->password)) {
            RateLimiter::hit($limit, 600);

            throw ValidationException::withMessages(['password' => 'That is not this account’s password.']);
        }
        RateLimiter::clear($limit);

        $pending = (array) $request->session()->pull(self::LINK);
        $this->google->link($user, (string) $pending['sub']);

        return SignIn::complete($request, $user, (bool) ($pending['remember'] ?? true), 'google');
    }

    private function linkingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::LINK);
        if (! is_array($pending) || now()->getTimestamp() - (int) ($pending['at'] ?? 0) > 600) {
            return null;
        }

        return User::find((int) $pending['user']);
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
