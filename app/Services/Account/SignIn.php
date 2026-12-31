<?php

namespace App\Services\Account;

use App\Models\User;
use App\Services\Teams\TeamContext;
use App\Services\Teams\Teams;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The last step of every way in (password, Google, a support sign-in link): with two-step sign-in on and
 * an untrusted browser, the code page first (TwoFactor::begin); otherwise signed in at once.
 */
final class SignIn
{
    /** @param  string  $via  password | google | link */
    public static function complete(Request $request, User $user, bool $remember, string $via, ?string $then = null): RedirectResponse
    {
        if (TwoFactor::required($request, $user)) {
            if (Auth::check()) {
                Auth::guard('web')->logout();
            }
            $request->session()->regenerate();
            TwoFactor::begin($request, $user, $remember, $via);
            if ($then !== null) {
                $request->session()->put('url.intended', $then);
            }

            return redirect()->route('two-factor.challenge');
        }

        self::now($request, $user, $remember);

        return $then !== null ? redirect()->to($then) : redirect()->intended(route('dashboard'));
    }

    /**
     * Signs the person in on this browser (a new session id). Someone who works in other accounts (team accounts) or
     * was invited to one is asked where to work when they reach the dashboard.
     */
    public static function now(Request $request, User $user, bool $remember): void
    {
        Auth::login($user, $remember);
        $request->session()->regenerate();
        $teams = app(Teams::class);
        if ($teams->workspaces($user)->isNotEmpty() || $teams->invitationsFor($user)->isNotEmpty()) {
            $request->session()->put(TeamContext::CHOOSE, true);
        }
    }
}
