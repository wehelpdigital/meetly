<?php

namespace App\Services\Account;

use App\Jobs\SyncClientToAxis;
use App\Models\CloudApp;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * "Sign in with Google", through Meetly's own Google project (the one set up in Admin › Cloud saving, with
 * "sign_in" switched on there). Asks only for the person's name and e-mail (openid email profile, Google's
 * basic permissions), with Laravel's HTTP client: no package.
 *
 *   redirectUrl  Google's consent page, back to auth.google.callback
 *   person       code → access token → who it is (userinfo): {sub, email, name}; the e-mail must be verified by Google
 *   linked       the account already linked to that Google account
 *   sameEmail    else the account with that e-mail: linked (link) once its password is typed on the link page
 *   create       else a new Free account (verified, with no password chosen yet)
 */
final class GoogleSignIn
{
    public const SCOPE = 'openid email profile';

    public static function app(): ?CloudApp
    {
        try {
            $app = CloudApp::for('google');
        } catch (Throwable) {
            return null;
        }

        return $app && $app->sign_in ? $app : null;
    }

    public static function available(): bool
    {
        return self::app() !== null;
    }

    public static function redirectUri(): string
    {
        return route('auth.google.callback');
    }

    public function redirectUrl(CloudApp $app, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $app->client_id,
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'prompt' => 'select_account',
            'state' => $state,
        ]);
    }

    /**
     * Who signed in at Google.
     *
     * @return array{sub: string, email: string, name: string}
     */
    public function person(CloudApp $app, string $code): array
    {
        try {
            $tokens = Http::acceptJson()->connectTimeout(8)->timeout(20)->asForm()->post('https://oauth2.googleapis.com/token', [
                'client_id' => $app->client_id,
                'client_secret' => $app->client_secret,
                'code' => $code,
                'grant_type' => 'authorization_code',
                'redirect_uri' => self::redirectUri(),
            ]);
            if (! $tokens->successful() || ! is_string($tokens->json('access_token'))) {
                throw new RuntimeException(in_array($tokens->json('error'), ['invalid_client', 'unauthorized_client', 'redirect_uri_mismatch'], true)
                    ? 'Signing in with Google is not set up correctly at LemonJuice yet. Log in with your e-mail and password.'
                    : 'Google did not finish the sign-in. Try again.');
            }
            $info = Http::acceptJson()->connectTimeout(8)->timeout(20)->withToken((string) $tokens->json('access_token'))
                ->get('https://openidconnect.googleapis.com/v1/userinfo');
        } catch (ConnectionException) {
            throw new RuntimeException('Google did not answer. Try again in a moment.');
        }

        $sub = (string) $info->json('sub');
        $email = Str::lower(trim((string) $info->json('email')));
        if (! $info->successful() || ! preg_match('/^[0-9A-Za-z_-]{1,64}$/', $sub) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Google did not say who you are. Try again.');
        }
        if ($info->json('email_verified') !== true && $info->json('email_verified') !== 'true') {
            throw new RuntimeException('Google has not confirmed that e-mail address yet. Log in with your e-mail and password instead.');
        }

        return ['sub' => $sub, 'email' => mb_substr($email, 0, 190), 'name' => mb_substr(trim((string) $info->json('name')), 0, 80)];
    }

    /** The account already linked to this Google account. */
    public function linked(string $sub): ?User
    {
        return User::where('google_id', $sub)->first();
    }

    /**
     * The account with the same e-mail. It is linked only after its password is typed once (link): with e-mail
     * checks off, anyone could have made an account with someone else's address, and that person still knows its password.
     */
    public function sameEmail(string $email): ?User
    {
        return User::where('email', Str::lower($email))->first();
    }

    public function link(User $user, string $sub): void
    {
        User::where('google_id', $sub)->whereKeyNot($user->id)->update(['google_id' => null]);
        $user->forceFill(['google_id' => $sub] + ($user->hasVerifiedEmail() ? [] : ['email_verified_at' => now()]))->save();
    }

    /**
     * A new Free account for this Google person: verified, with no password chosen yet.
     *
     * @param  array{sub: string, email: string, name: string}  $person
     */
    public function create(array $person): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $person['name'] !== '' ? $person['name'] : Str::before($person['email'], '@'),
            'email' => $person['email'],
            'password' => Str::random(40),
            'password_unset' => true,
            'google_id' => $person['sub'],
            'plan' => 'free',
            'status' => 'active',
            'email_verified_at' => now(),
        ])->save();

        event(new Registered($user));
        SyncClientToAxis::dispatch($user->id);

        return $user;
    }
}
