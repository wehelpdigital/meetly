<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAction;
use App\Models\CloudApp;
use App\Models\User;
use App\Services\Account\GoogleSignIn;
use App\Services\Account\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminSignInSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    public function test_an_admin_switches_google_sign_in_on_and_off(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get(route('admin.cloud.index'))->assertOk()->assertSee('Set up Google Drive above first');

        $app = CloudApp::factory()->create();
        $this->get(route('admin.cloud.index'))->assertSee(GoogleSignIn::redirectUri())->assertSee('Switch on Sign in with Google');
        $this->assertFalse(GoogleSignIn::available());

        $this->put(route('admin.cloud.sign-in'), ['sign_in' => '1'])->assertRedirect(route('admin.cloud.index').'#google-sign-in');
        $this->assertTrue($app->fresh()->sign_in);
        $this->assertTrue(GoogleSignIn::available());
        $this->assertSame(1, AdminAction::where('action', 'cloud-app.sign-in')->count());

        $this->put(route('admin.cloud.sign-in'), ['sign_in' => '0']);
        $this->assertFalse(GoogleSignIn::available());
    }

    public function test_customers_cannot_switch_it(): void
    {
        CloudApp::factory()->create();

        $this->actingAs(User::factory()->create())->put(route('admin.cloud.sign-in'), ['sign_in' => '1'])->assertForbidden();
        $this->assertFalse(GoogleSignIn::available());
    }

    public function test_an_admin_turns_two_step_sign_in_off_for_someone_locked_out(): void
    {
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create();
        $client->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();
        TwoFactor::newRecoveryCodes($client);

        $this->actingAs($admin)->get(route('admin.clients.show', $client))->assertSee('Turn off two-step sign-in');
        $this->post(route('admin.clients.two-factor-off', $client))->assertRedirect(route('admin.clients.show', $client))->assertSessionHas('success');

        $client->refresh();
        $this->assertFalse($client->hasTwoFactor());
        $this->assertSame(0, TwoFactor::recoveryCodesLeft($client));
        $this->assertSame(1, AdminAction::where('action', 'two-factor.off')->where('target_user_id', $client->id)->count());
        $this->get(route('admin.clients.show', $client))->assertDontSee('Turn off two-step sign-in');
    }
}
