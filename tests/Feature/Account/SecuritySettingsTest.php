<?php

namespace Tests\Feature\Account;

use App\Http\Controllers\App\SecurityController;
use App\Mail\TwoFactorCodeMail;
use App\Models\CloudApp;
use App\Models\User;
use App\Services\Account\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SecuritySettingsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'a-good-password';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    private function user(): User
    {
        return User::factory()->create(['password' => self::PASSWORD]);
    }

    /** Opens Settings, which keeps a new key in the session; returns it. */
    private function openSecurity(User $user): string
    {
        $this->actingAs($user)->get(route('settings.index'))->assertOk()
            ->assertSee('Two-step sign-in')->assertSee('data-two-factor-qr', false);

        return (string) session(SecurityController::SETUP_SECRET);
    }

    public function test_guests_cannot_change_it(): void
    {
        $this->put(route('security.app.confirm'), ['code' => '123456'])->assertRedirect(route('login'));
        $this->post(route('security.recovery'))->assertRedirect(route('login'));
    }

    public function test_the_tab_shows_one_key_until_it_is_used(): void
    {
        $user = $this->user();
        $secret = $this->openSecurity($user);

        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->get(route('settings.index'))->assertSee(TwoFactor::spaced($secret))->assertSee('otpauth://totp/LemonJuice.io', false);
        $this->assertSame($secret, session(SecurityController::SETUP_SECRET));
    }

    public function test_the_app_turns_on_with_its_code_and_the_password(): void
    {
        $user = $this->user();
        $secret = $this->openSecurity($user);
        $code = TwoFactor::codeAt($secret, TwoFactor::currentStep());

        $this->put(route('security.app.confirm'), ['code' => $code, 'current_password' => 'wrong'])->assertSessionHasErrorsIn('app', 'current_password');
        $this->put(route('security.app.confirm'), ['code' => '000000', 'current_password' => self::PASSWORD])->assertSessionHasErrorsIn('app', 'code');
        $this->assertFalse($user->fresh()->hasTwoFactor());

        $this->put(route('security.app.confirm'), ['code' => $code, 'current_password' => self::PASSWORD])
            ->assertRedirect(route('settings.index').'#security')->assertSessionHas('recoveryCodes');
        $user->refresh();
        $this->assertTrue($user->hasTwoFactor());
        $this->assertSame($secret, $user->two_factor_secret);
        $this->assertNotSame($secret, (string) $user->getRawOriginal('two_factor_secret'), 'The key is kept encrypted.');
        $this->assertSame(TwoFactor::RECOVERY_CODES, TwoFactor::recoveryCodesLeft($user));
        $this->assertCount(8, session('recoveryCodes'));
        $this->assertNull(session(SecurityController::SETUP_SECRET));

        $this->get(route('settings.index'))->assertSee('Remove the app')->assertDontSee('data-two-factor-qr', false);
    }

    public function test_codes_by_e_mail_turn_on_once_one_arrives(): void
    {
        Mail::fake();
        $user = $this->user();
        $this->actingAs($user)->get(route('settings.index'))->assertSee('Codes by e-mail');

        $this->post(route('security.email.code'), ['current_password' => self::PASSWORD])->assertSessionHas('success');
        $code = null;
        Mail::assertSent(TwoFactorCodeMail::class, function (TwoFactorCodeMail $mail) use (&$code) {
            $code = $mail->code;

            return $mail->purpose === 'setup';
        });
        $this->get(route('settings.index'))->assertSee('The code we e-mailed you');

        $this->put(route('security.email.confirm'), ['code' => '000000'])->assertSessionHasErrorsIn('emailCode', 'code');
        $this->put(route('security.email.confirm'), ['code' => $code])->assertSessionHas('recoveryCodes');
        $this->assertNotNull($user->fresh()->two_factor_email_at);
    }

    public function test_e_mail_codes_are_not_offered_while_meetly_cannot_send_e_mail(): void
    {
        Mail::fake();
        config(['mail.default' => 'log']);
        $user = $this->user();

        $this->actingAs($user)->get(route('settings.index'))->assertDontSee('data-two-factor-email', false);
        $this->post(route('security.email.code'), ['current_password' => self::PASSWORD])->assertSessionHas('error');
        Mail::assertNothingSent();
    }

    public function test_turning_off_the_last_way_turns_it_all_off(): void
    {
        $user = $this->user();
        $user->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now(), 'two_factor_email_at' => now()])->save();
        TwoFactor::newRecoveryCodes($user);

        $this->actingAs($user)->delete(route('security.app.destroy'), ['current_password' => 'wrong'])->assertSessionHasErrorsIn('off-app', 'current_password');
        $this->delete(route('security.app.destroy'), ['current_password' => self::PASSWORD])->assertSessionHas('success');
        $user->refresh();
        $this->assertNull($user->two_factor_secret);
        $this->assertTrue($user->hasTwoFactor(), 'E-mail codes are still on.');
        $this->assertSame(8, TwoFactor::recoveryCodesLeft($user));

        $this->delete(route('security.email.destroy'), ['current_password' => self::PASSWORD]);
        $user->refresh();
        $this->assertFalse($user->hasTwoFactor());
        $this->assertSame(0, TwoFactor::recoveryCodesLeft($user));
    }

    public function test_new_recovery_codes_replace_the_old_ones(): void
    {
        $user = $this->user();
        $user->forceFill(['two_factor_email_at' => now()])->save();
        $old = TwoFactor::newRecoveryCodes($user);

        $this->actingAs($user)->post(route('security.recovery'), ['current_password' => 'wrong'])->assertSessionHasErrorsIn('recovery', 'current_password');
        $this->post(route('security.recovery'), ['current_password' => self::PASSWORD])->assertSessionHas('recoveryCodes');
        $this->assertFalse(TwoFactor::useRecoveryCode($user->fresh(), $old[0]));
        $this->assertTrue(TwoFactor::useRecoveryCode($user->fresh(), session('recoveryCodes')[0]));
    }

    public function test_an_account_made_with_google_chooses_a_password_without_the_old_one(): void
    {
        CloudApp::factory()->create(['sign_in' => true]);
        $user = User::factory()->create(['password' => 'random-unknown-one']);
        $user->forceFill(['password_unset' => true, 'google_id' => '1234567890'])->save();

        $this->actingAs($user)->get(route('settings.index'))->assertSee('Choose a password')->assertSee('To stop using Google, first');
        $this->delete(route('security.google.destroy'))->assertSessionHas('error');
        $this->assertNotNull($user->fresh()->google_id);

        $this->put(route('settings.password'), ['password' => 'my-own-password', 'password_confirmation' => 'my-own-password'])->assertSessionHas('success');
        $user->refresh();
        $this->assertFalse($user->password_unset);

        $this->delete(route('security.google.destroy'), ['current_password' => 'my-own-password'])->assertSessionHas('success');
        $this->assertNull($user->fresh()->google_id);
    }

    public function test_a_password_account_still_needs_its_current_password_to_change_it(): void
    {
        $user = $this->user();

        $this->actingAs($user)->put(route('settings.password'), ['password' => 'my-own-password', 'password_confirmation' => 'my-own-password'])
            ->assertSessionHasErrorsIn('password', 'current_password');
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, string>}> */
    public static function changesThatNeedThePassword(): array
    {
        return [
            'remove the app' => ['delete', 'security.app.destroy', []],
            'stop e-mail codes' => ['delete', 'security.email.destroy', []],
            'new recovery codes' => ['post', 'security.recovery', []],
            'send an e-mail code' => ['post', 'security.email.code', []],
        ];
    }

    #[DataProvider('changesThatNeedThePassword')]
    public function test_changes_need_the_password(string $method, string $route, array $input): void
    {
        $user = $this->user();
        $user->forceFill(['two_factor_email_at' => now(), 'two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();

        $this->actingAs($user)->{$method}(route($route), $input)->assertSessionHas('errors');
        $this->assertTrue($user->fresh()->hasTwoFactor());
    }
}
