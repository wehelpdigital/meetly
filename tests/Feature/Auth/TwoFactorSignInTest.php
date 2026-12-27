<?php

namespace Tests\Feature\Auth;

use App\Mail\TwoFactorCodeMail;
use App\Models\User;
use App\Services\Account\TwoFactor;
use App\Services\Admin\AccountActions;
use App\Support\QrCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Tests\TestCase;

class TwoFactorSignInTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private const PASSWORD = 'a-good-password';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->travelTo(now()->startOfMinute());
    }

    private function withApp(array $over = []): User
    {
        return User::factory()->create(['password' => self::PASSWORD] + $over)->forceFill([
            'two_factor_secret' => self::SECRET,
            'two_factor_confirmed_at' => now()->subDay(),
            'two_factor_recovery_codes' => [],
        ]);
    }

    private function logIn(User $user, bool $remember = false)
    {
        return $this->post(route('login'), ['email' => $user->email, 'password' => self::PASSWORD] + ($remember ? ['remember' => '1'] : []));
    }

    private function codeNow(): string
    {
        return TwoFactor::codeAt(self::SECRET, TwoFactor::currentStep());
    }

    public function test_the_codes_match_the_authenticator_standard(): void
    {
        // RFC 6238's SHA-1 key "12345678901234567890" at 59 seconds is 94287082 (6 digits: 287082).
        $this->assertSame('287082', TwoFactor::codeAt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1));
        $this->assertSame('081804', TwoFactor::codeAt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(1111111109, 30)));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', TwoFactor::newSecret());
        $this->assertSame('JBSW Y3DP EHPK 3PXP JBSW Y3DP EHPK 3PXP', TwoFactor::spaced(self::SECRET));
    }

    public function test_the_qr_code_grows_with_the_link_and_has_its_limit(): void
    {
        $this->assertCount(21, QrCode::matrix('A'));
        $this->assertCount(57, QrCode::matrix(str_repeat('x', 213)));
        $user = User::factory()->make(['email' => 'juan@example.com']);
        $url = TwoFactor::otpauthUrl($user, self::SECRET);
        $this->assertSame('otpauth://totp/LemonJuice.io:juan%40example.com?secret='.self::SECRET.'&issuer=LemonJuice.io&digits=6&period=30', $url);
        $this->assertStringStartsWith('<svg', TwoFactor::qrSvg($user, self::SECRET));
        $this->assertStringStartsWith('otpauth://totp/LemonJuice.io?', TwoFactor::otpauthUrl(User::factory()->make(['email' => str_repeat('a', 150).'@example.com']), self::SECRET));

        $this->expectException(InvalidArgumentException::class);
        QrCode::matrix(str_repeat('x', 214));
    }

    public function test_without_two_step_sign_in_the_password_is_enough(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);

        $this->logIn($user)->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_with_an_app_the_code_comes_after_the_password(): void
    {
        $user = $this->withApp();
        $user->save();

        $this->logIn($user, true)->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
        $this->get(route('two-factor.challenge'))->assertOk()->assertSee('One more step')->assertSee('Authenticator app');

        $this->post(route('two-factor.store'), ['method' => 'app', 'code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->post(route('two-factor.store'), ['method' => 'app', 'code' => $this->codeNow()])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->remember_token, 'Keep me logged in carries over the code page.');
    }

    public function test_a_code_works_only_once(): void
    {
        $user = $this->withApp();
        $user->save();
        $code = $this->codeNow();

        $this->logIn($user);
        $this->post(route('two-factor.store'), ['method' => 'app', 'code' => $code])->assertRedirect(route('dashboard'));
        $this->post(route('logout'));

        $this->logIn($user);
        $this->post(route('two-factor.store'), ['method' => 'app', 'code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_code_from_the_last_half_minute_still_counts(): void
    {
        $user = $this->withApp();
        $user->save();
        $code = $this->codeNow();
        $this->travel(TwoFactor::STEP)->seconds();

        $this->logIn($user);
        $this->post(route('two-factor.store'), ['method' => 'app', 'code' => $code])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_trusted_device_skips_the_code_until_the_password_changes(): void
    {
        $user = $this->withApp();
        $user->save();

        $this->logIn($user);
        $response = $this->post(route('two-factor.store'), ['method' => 'app', 'code' => $this->codeNow(), 'trust' => '1']);
        $response->assertCookie(TwoFactor::TRUST_COOKIE);
        $cookie = $response->getCookie(TwoFactor::TRUST_COOKIE);
        $this->post(route('logout'));

        $this->withCookie(TwoFactor::TRUST_COOKIE, $cookie->getValue());
        $this->logIn($user)->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->post(route('logout'));

        $user->fresh()->forceFill(['password' => 'another-good-password'])->save();
        $this->post(route('login'), ['email' => $user->email, 'password' => 'another-good-password'])->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
    }

    public function test_codes_by_e_mail_are_sent_when_the_page_opens(): void
    {
        Mail::fake();
        $user = User::factory()->create(['password' => self::PASSWORD]);
        $user->forceFill(['two_factor_email_at' => now(), 'two_factor_recovery_codes' => []])->save();

        $this->logIn($user)->assertRedirect(route('two-factor.challenge'));
        $this->get(route('two-factor.challenge'))->assertOk()->assertSee('we e-mailed', false);

        $code = null;
        Mail::assertSent(TwoFactorCodeMail::class, function (TwoFactorCodeMail $mail) use ($user, &$code) {
            $code = $mail->code;

            return $mail->hasTo($user->email) && $mail->purpose === 'sign-in';
        });
        $this->get(route('two-factor.challenge'));
        Mail::assertSentCount(1); // not again while it is good

        $this->post(route('two-factor.store'), ['method' => 'email', 'code' => $code])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_new_e_mail_code_waits_a_minute(): void
    {
        Mail::fake();
        $user = User::factory()->create(['password' => self::PASSWORD]);
        $user->forceFill(['two_factor_email_at' => now()])->save();
        $this->logIn($user);
        $this->get(route('two-factor.challenge'));

        $this->from(route('two-factor.challenge'))->post(route('two-factor.email'))->assertSessionHas('status');
        $this->from(route('two-factor.challenge'))->post(route('two-factor.email'))->assertSessionHasErrors('code');
        Mail::assertSentCount(2);
    }

    public function test_too_many_wrong_codes_send_them_back_to_the_password(): void
    {
        $user = $this->withApp();
        $user->save();
        $this->logIn($user);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('two-factor.store'), ['method' => 'app', 'code' => '111111'])->assertSessionHasErrors('code');
        }
        $this->post(route('two-factor.store'), ['method' => 'app', 'code' => $this->codeNow()])->assertRedirect(route('login'));
        $this->assertGuest();
        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
    }

    public function test_a_recovery_code_works_once(): void
    {
        $user = $this->withApp();
        $user->save();
        $codes = TwoFactor::newRecoveryCodes($user);

        $this->logIn($user);
        $this->post(route('two-factor.store'), ['method' => 'recovery', 'code' => strtoupper($codes[0])])
            ->assertRedirect(route('dashboard'))->assertSessionHas('warning');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(7, TwoFactor::recoveryCodesLeft($user->fresh()));
        $this->post(route('logout'));

        $this->logIn($user);
        $this->post(route('two-factor.store'), ['method' => 'recovery', 'code' => $codes[0]])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertNotContains($codes[1], (array) $user->fresh()->two_factor_recovery_codes, 'Only hashes are kept.');
    }

    public function test_the_code_page_needs_a_password_typed_in_the_last_ten_minutes(): void
    {
        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
        $this->post(route('two-factor.store'), ['method' => 'app', 'code' => '123456'])->assertRedirect(route('login'));

        $user = $this->withApp();
        $user->save();
        $this->logIn($user);
        $this->travel(11)->minutes();
        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
    }

    public function test_a_support_sign_in_link_asks_for_the_code_too(): void
    {
        $user = $this->withApp();
        $user->save();
        Cache::put(AccountActions::signInKey(str_repeat('n', 48)), $user->id, now()->addMinutes(30));
        $url = URL::temporarySignedRoute('login.link', now()->addMinutes(30), ['user' => $user->id, 'nonce' => str_repeat('n', 48)]);

        $this->get($url)->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
        $this->post(route('two-factor.store'), ['method' => 'app', 'code' => $this->codeNow()])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }
}
