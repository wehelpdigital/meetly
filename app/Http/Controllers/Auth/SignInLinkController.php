<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Account\SignIn;
use App\Services\Admin\AccountActions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Opens a one-time sign-in link support e-mailed (AccountActions::sendSignInLink):
 * the URL is signed and expires after 30 minutes, and its nonce works once.
 * Whoever was signed in on this browser is signed out first. With two-step
 * sign-in on, the code is asked for too (an admin can turn it off for someone
 * who lost their phone and their recovery codes).
 */
class SignInLinkController extends Controller
{
    public function __invoke(Request $request, int $user, string $nonce): RedirectResponse
    {
        $account = AccountActions::redeemSignInLink($user, $nonce);
        if (! $account || str_ends_with((string) $account->email, '@meetly.invalid')) {
            return redirect()->route('login')->withErrors(['email' => 'That sign-in link was already used or has expired. Ask support for a new one, or reset your password.']);
        }

        if (Auth::check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }

        if (! $account->hasVerifiedEmail()) {
            $account->markEmailAsVerified();
        }

        $response = SignIn::complete($request, $account, false, 'link', route('dashboard'));

        return Auth::check() ? $response->with('success', 'Welcome back, '.$account->firstName().'! You can set a new password in Settings.') : $response;
    }
}
