<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Account\GoogleSignIn;
use App\Services\Account\SignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Log in with the e-mail and password (then the two-step code, when it is on: SignIn), or with Google. */
class LoginController extends Controller
{
    public function create(): View
    {
        return view('auth.login', ['google' => GoogleSignIn::available()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $guard = Auth::guard('web');
        if (! $guard->validate(['email' => strtolower($credentials['email']), 'password' => $credentials['password']])) {
            throw ValidationException::withMessages(['email' => 'That e-mail and password don\'t match an account.']);
        }
        /** @var User $user */
        $user = $guard->getLastAttempted();

        return SignIn::complete($request, $user, $request->boolean('remember'), 'password');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
