<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Admin\AccountActions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Opens a one-time sign-in link support e-mailed (AccountActions::sendSignInLink):
 * the URL is signed and expires after 30 minutes, and its nonce works once.
 * Whoever was signed in on this browser is signed out first.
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

        Auth::login($account);
        $request->session()->regenerate();
        if (! $account->hasVerifiedEmail()) {
            $account->markEmailAsVerified();
        }

        return redirect()->route('dashboard')->with('success', 'Welcome back, '.$account->firstName().'! You can set a new password in Settings.');
    }
}
