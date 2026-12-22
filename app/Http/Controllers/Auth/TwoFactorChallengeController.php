<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Account\SignIn;
use App\Services\Account\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * The code page after the password (or Google), when two-step sign-in is on (TwoFactor):
 *
 *   show    the code from the authenticator app, or the one e-mailed (sent by itself when e-mail is the only way),
 *           or a recovery code
 *   store   checks it: right → signed in (and, if ticked, this browser is trusted for 30 days);
 *           5 wrong codes for one account in 10 minutes → back to the password
 *   email   sends a new e-mailed code (once a minute)
 */
class TwoFactorChallengeController extends Controller
{
    private const MAX_WRONG = 5;

    public function show(Request $request): View|RedirectResponse
    {
        $user = TwoFactor::pendingUser($request);
        if (! $user) {
            return $this->expired($request);
        }

        $appOn = $user->two_factor_confirmed_at !== null;
        $emailOn = $user->two_factor_email_at !== null && TwoFactor::emailAvailable();
        if ($emailOn && ! $appOn && ! TwoFactor::emailCodeWaiting($user, 'sign-in')) {
            $this->sendEmail($user);
        }

        return view('auth.two-factor', [
            'appOn' => $appOn,
            'emailOn' => $emailOn,
            'method' => (string) old('method', $appOn ? 'app' : ($emailOn ? 'email' : 'recovery')),
            'email' => $this->masked((string) $user->email),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = TwoFactor::pendingUser($request);
        if (! $user) {
            return $this->expired($request);
        }
        $data = $request->validate([
            'method' => ['required', 'in:app,email,recovery'],
            'code' => ['required', 'string', 'max:40'],
            'trust' => ['nullable', 'boolean'],
        ], ['code.required' => 'Type the code.']);

        $limit = 'two-factor:'.$user->id;
        if (RateLimiter::tooManyAttempts($limit, self::MAX_WRONG)) {
            TwoFactor::finish($request);

            return redirect()->route('login')->withErrors(['email' => 'Too many wrong codes. Log in again in '.max(1, (int) ceil(RateLimiter::availableIn($limit) / 60)).' minutes.']);
        }

        $right = match ($data['method']) {
            'app' => TwoFactor::verifyApp($user, $data['code']),
            'email' => $user->two_factor_email_at !== null && TwoFactor::verifyEmailCode($user, 'sign-in', $data['code']),
            default => TwoFactor::useRecoveryCode($user, $data['code']),
        };
        if (! $right) {
            RateLimiter::hit($limit, 600);

            throw ValidationException::withMessages(['code' => match ($data['method']) {
                'app' => 'That code isn’t right. Type the 6 digits your app shows now.',
                'email' => 'That code isn’t right, or it has run out. Send a new one.',
                default => 'That isn’t one of your recovery codes, or it was used already.',
            }]);
        }

        RateLimiter::clear($limit);
        $pending = (array) TwoFactor::pending($request);
        TwoFactor::finish($request);
        SignIn::now($request, $user, (bool) ($pending['remember'] ?? false));
        if ($request->boolean('trust')) {
            Cookie::queue(TwoFactor::trustCookie($user->fresh()));
        }

        $response = redirect()->intended(route('dashboard'));
        if ($data['method'] === 'recovery') {
            $left = TwoFactor::recoveryCodesLeft($user);
            $response->with('warning', 'You used a recovery code. '.($left === 0 ? 'None are left' : $left.' '.($left === 1 ? 'is' : 'are').' left').': make new ones in Settings › Security.');
        }

        return $response;
    }

    public function email(Request $request): RedirectResponse
    {
        $user = TwoFactor::pendingUser($request);
        if (! $user) {
            return $this->expired($request);
        }
        if (! $user->two_factor_email_at || ! TwoFactor::emailAvailable()) {
            return back();
        }
        $limit = 'two-factor-mail:'.$user->id;
        if (RateLimiter::tooManyAttempts($limit, 1)) {
            return back()->withInput(['method' => 'email'])->withErrors(['code' => 'A code was sent a moment ago. Wait a minute before asking for another.']);
        }
        RateLimiter::hit($limit, 60);

        return $this->sendEmail($user)
            ? back()->withInput(['method' => 'email'])->with('status', 'A new code is on its way to '.$this->masked((string) $user->email).'.')
            : back()->withInput(['method' => 'email'])->withErrors(['code' => 'The e-mail could not be sent just now. Use your app or a recovery code.']);
    }

    private function sendEmail(User $user): bool
    {
        try {
            TwoFactor::sendEmailCode($user, 'sign-in');

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function expired(Request $request): RedirectResponse
    {
        TwoFactor::finish($request);

        return redirect()->route('login')->with('status', 'Please log in again.');
    }

    /** "ju•••@gmail.com" */
    private function masked(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 2).'•••@'.$domain;
    }
}
