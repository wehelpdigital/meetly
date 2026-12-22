<?php

namespace Tests\Feature\Auth;

use App\Models\CloudApp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleSignInTest extends TestCase
{
    use RefreshDatabase;

    private CloudApp $googleApp;

    /** What Google's userinfo says about the person. */
    private array $person = ['sub' => '109876543210987654321', 'email' => 'Liza.Reyes@gmail.com', 'email_verified' => true, 'name' => 'Liza Reyes'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->googleApp = CloudApp::factory()->create(['sign_in' => true]);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3599, 'token_type' => 'Bearer']),
            'openidconnect.googleapis.com/v1/userinfo' => fn () => Http::response($this->person),
            '*' => Http::response([], 404),
        ]);
    }

    /** Goes to Google and back; the callback's response. */
    private function signInWithGoogle(array $query = [])
    {
        $to = $this->get(route('auth.google'))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($to, PHP_URL_QUERY), $params);

        return $this->get(route('auth.google.callback', $query + ['state' => $params['state'], 'code' => '4/0Atest']));
    }

    public function test_the_buttons_show_only_once_an_admin_switched_it_on(): void
    {
        $this->get(route('login'))->assertSee('Continue with Google');
        $this->get(route('register'))->assertSee('Sign up with Google');

        $this->googleApp->forceFill(['sign_in' => false])->save();
        $this->get(route('login'))->assertDontSee('Continue with Google');
        $this->get(route('register'))->assertDontSee('Sign up with Google');
        $this->get(route('auth.google'))->assertRedirect(route('login'));
    }

    public function test_it_asks_google_only_for_the_name_and_e_mail(): void
    {
        $to = (string) $this->get(route('auth.google'))->headers->get('Location');

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $to);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $params);
        $this->assertSame($this->googleApp->client_id, $params['client_id']);
        $this->assertSame(route('auth.google.callback'), $params['redirect_uri']);
        $this->assertSame('openid email profile', $params['scope']);
        $this->assertSame(40, strlen($params['state']));
    }

    public function test_a_new_person_gets_a_free_verified_account(): void
    {
        $this->signInWithGoogle()->assertRedirect(route('dashboard'));

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('liza.reyes@gmail.com', $user->email);
        $this->assertSame('Liza Reyes', $user->name);
        $this->assertSame('109876543210987654321', $user->google_id);
        $this->assertSame('free', $user->planKey());
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue($user->password_unset);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['code'] === '4/0Atest' && $request['redirect_uri'] === route('auth.google.callback') && $request['client_secret'] === $this->googleApp->client_secret);
    }

    public function test_a_plan_picked_before_signing_up_leads_to_checkout(): void
    {
        $this->get(route('register', ['plan' => 'starter']))->assertOk();

        $this->signInWithGoogle()->assertRedirect(route('billing.index', ['plan' => 'starter']).'#plans');
    }

    public function test_a_linked_google_account_signs_in_and_two_step_still_applies(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['google_id' => $this->person['sub'], 'two_factor_email_at' => now()])->save();

        $this->signInWithGoogle()->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
        $this->get(route('two-factor.challenge'))->assertOk()->assertSee('One more step');
    }

    public function test_an_account_with_the_same_e_mail_is_linked_after_its_password(): void
    {
        $user = User::factory()->create(['email' => 'liza.reyes@gmail.com', 'password' => 'her-own-password']);

        $this->signInWithGoogle()->assertRedirect(route('auth.google.link'));
        $this->assertGuest();
        $this->get(route('auth.google.link'))->assertOk()->assertSee('liza.reyes@gmail.com');

        $this->post(route('auth.google.link'), ['password' => 'not-it'])->assertSessionHasErrors('password');
        $this->assertNull($user->fresh()->google_id);

        $this->post(route('auth.google.link'), ['password' => 'her-own-password'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertSame($this->person['sub'], $user->fresh()->google_id);
        $this->assertSame(1, User::count());
    }

    public function test_an_e_mail_google_has_not_confirmed_is_refused(): void
    {
        $this->person['email_verified'] = false;

        $this->signInWithGoogle()->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertSame(0, User::count());
        $this->assertGuest();
    }

    public function test_a_forged_or_cancelled_return_signs_nobody_in(): void
    {
        $this->get(route('auth.google'));
        $this->get(route('auth.google.callback', ['state' => str_repeat('x', 40), 'code' => 'abc']))->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->signInWithGoogle(['error' => 'access_denied'])->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertSame(0, User::count());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'oauth2.googleapis.com/token'));
    }

    public function test_the_link_page_needs_a_google_sign_in_first(): void
    {
        $this->get(route('auth.google.link'))->assertRedirect(route('login'));
        $this->post(route('auth.google.link'), ['password' => 'x'])->assertRedirect(route('login'));
    }
}
