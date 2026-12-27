<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Account\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Settings › Security: two-step sign-in (TwoFactor) and the Google account that signs in.
 *
 *   confirmApp     the authenticator app: the key shown on the page (kept in the session until then) + its code
 *   sendEmailCode  codes by e-mail, step 1: a code to the account's e-mail
 *   confirmEmail   step 2: that code typed back turns them on
 *   destroyApp / destroyEmail   one way off (the last one off turns two-step sign-in off)
 *   recoveryCodes  new recovery codes (the old ones stop working); shown once
 *   unlinkGoogle   Google no longer signs in to this account (only with a password chosen)
 *
 * Each change asks for the password, so someone at an unlocked computer can't change it; an account made
 * with Google that has no password yet is asked nothing (it has none to type).
 */
class SecurityController extends Controller
{
    public const SETUP_SECRET = 'two_factor.setup_secret';

    public function confirmApp(Request $request): RedirectResponse
    {
        $user = $request->user();
        $this->checkPassword($request, 'app');
        $secret = (string) $request->session()->get(self::SETUP_SECRET, '');
        $request->validateWithBag('app', ['code' => ['required', 'string', 'max:12']], ['code.required' => 'Type the 6-digit code your app shows.']);

        $step = $secret !== '' ? TwoFactor::matchStep($secret, (string) $request->input('code')) : null;
        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'That code isn’t right. Check the app shows “LemonJuice.io”, then type the 6 digits it shows now.'])->errorBag('app');
        }

        $first = ! $user->hasTwoFactor();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step])->save();
        $request->session()->forget(self::SETUP_SECRET);

        return $this->done($user, $first, 'Your authenticator app is set up. LemonJuice asks for its code each time you sign in.');
    }

    public function sendEmailCode(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! TwoFactor::emailAvailable()) {
            return $this->back()->with('error', 'LemonJuice can’t send e-mail just now. Use an authenticator app instead.');
        }
        $this->checkPassword($request, 'email');
        $limit = 'two-factor-setup-mail:'.$user->id;
        if (RateLimiter::tooManyAttempts($limit, 3)) {
            return $this->back()->with('error', 'Codes were sent a moment ago. Wait a few minutes, then try again.');
        }
        RateLimiter::hit($limit, 600);

        try {
            TwoFactor::sendEmailCode($user, 'setup');
        } catch (Throwable $e) {
            report($e);

            return $this->back()->with('error', 'The e-mail could not be sent just now. Try again later, or use an authenticator app.');
        }

        return $this->back()->with('success', 'A code is on its way to '.$user->email.'. Type it below.');
    }

    public function confirmEmail(Request $request): RedirectResponse
    {
        $user = $request->user();
        $request->validateWithBag('emailCode', ['code' => ['required', 'string', 'max:12']], ['code.required' => 'Type the code we e-mailed you.']);
        if (! TwoFactor::verifyEmailCode($user, 'setup', (string) $request->input('code'))) {
            throw ValidationException::withMessages(['code' => 'That code isn’t right, or it has run out. Send a new one.'])->errorBag('emailCode');
        }

        $first = ! $user->hasTwoFactor();
        $user->forceFill(['two_factor_email_at' => now()])->save();

        return $this->done($user, $first, 'Sign-in codes now come to '.$user->email.'.');
    }

    public function destroyApp(Request $request): RedirectResponse
    {
        return $this->turnOff($request, 'app');
    }

    public function destroyEmail(Request $request): RedirectResponse
    {
        return $this->turnOff($request, 'email');
    }

    public function recoveryCodes(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $user->hasTwoFactor()) {
            return $this->back();
        }
        $this->checkPassword($request, 'recovery');

        return $this->back()->with('recoveryCodes', TwoFactor::newRecoveryCodes($user))
            ->with('success', 'New recovery codes are ready. The old ones no longer work.');
    }

    public function unlinkGoogle(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user->password_unset) {
            return $this->back()->with('error', 'Choose a password first (Settings › Password), so you can still sign in without Google.');
        }
        $this->checkPassword($request, 'google');
        $user->forceFill(['google_id' => null])->save();

        return $this->back()->with('success', 'Google no longer signs in to your LemonJuice account. Use your e-mail and password.');
    }

    private function turnOff(Request $request, string $method): RedirectResponse
    {
        $user = $request->user();
        $this->checkPassword($request, 'off-'.$method);
        $user->forceFill($method === 'app'
            ? ['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null]
            : ['two_factor_email_at' => null])->save();
        if (! $user->hasTwoFactor()) {
            TwoFactor::disable($user);

            return $this->back()->with('success', 'Two-step sign-in is off. Your password alone signs you in.');
        }

        return $this->back()->with('success', $method === 'app' ? 'The authenticator app is removed. Codes come by e-mail.' : 'Codes no longer come by e-mail. Use your authenticator app.');
    }

    /** Turned on: the first way on also makes the recovery codes, shown once. */
    private function done(User $user, bool $first, string $message): RedirectResponse
    {
        $back = $this->back()->with('success', $message);

        return $first || TwoFactor::recoveryCodesLeft($user) === 0 ? $back->with('recoveryCodes', TwoFactor::newRecoveryCodes($user)) : $back;
    }

    private function checkPassword(Request $request, string $bag): void
    {
        if ($request->user()->password_unset) {
            return;
        }
        $request->validateWithBag($bag, ['current_password' => ['required', 'current_password']], [
            'current_password.required' => 'Type your password.',
            'current_password.current_password' => 'That is not your password.',
        ]);
    }

    private function back(): RedirectResponse
    {
        return redirect()->to(route('settings.index').'#security');
    }
}
