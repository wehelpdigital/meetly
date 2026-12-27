<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\SyncClientToAxis;
use App\Models\User;
use App\Services\Account\GoogleSignIn;
use App\Support\Plans;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/** Sign up (or with Google: GoogleSignInController). Everyone starts on Free; ?plan=pro takes them to checkout afterwards. */
class RegisterController extends Controller
{
    public function create(Request $request): View
    {
        $plan = (string) $request->query('plan', '');
        $onSale = array_key_exists($plan, Plans::purchasable());
        if ($onSale) {
            $request->session()->put('signup.plan', $plan);
        }

        return view('auth.register', ['plan' => $onSale ? Plans::get($plan) : null, 'google' => GoogleSignIn::available()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'string', 'lowercase', 'email:rfc', 'max:190', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'terms' => ['accepted'],
        ], [
            'email.unique' => 'There is already a LemonJuice account with this e-mail. Try logging in.',
            'terms.accepted' => 'Please agree to the Terms and Privacy Policy.',
        ]);

        $user = User::create([
            'name' => trim($data['name']),
            'email' => $data['email'],
            'password' => $data['password'],
            'plan' => 'free',
            'status' => 'active',
        ]);

        if (! config('meetly.verify_email')) {
            $user->markEmailAsVerified();
        }

        event(new Registered($user));
        Auth::login($user, true);
        $request->session()->regenerate();
        SyncClientToAxis::dispatch($user->id);

        $plan = $request->session()->pull('signup.plan');
        if ($plan && Plans::exists($plan)) {
            return redirect()->to(route('billing.index', ['plan' => $plan]).'#plans')->with('success', 'Welcome to LemonJuice! Choose how you want to pay for '.Plans::get($plan)['name'].'.');
        }

        return redirect()->route('dashboard')->with('success', 'Welcome to LemonJuice, '.$user->firstName().'! Start your first meeting in one click.');
    }
}
