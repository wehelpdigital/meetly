<?php

namespace Tests\Feature\Admin;

use App\Mail\PasswordChangedMail;
use App\Mail\SignInLinkMail;
use App\Models\AdminAction;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\FakesAxisAdmin;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

class ClientActionsTest extends TestCase
{
    use FakesAxisAdmin;
    use InteractsWithAxis;
    use RefreshDatabase;

    private User $admin;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->linkAxis();
        $this->fakeAxisAdmin();
        Mail::fake();
        Notification::fake();
        $this->admin = User::factory()->admin()->create(['name' => 'Mia Reyes']);
        $this->client = User::factory()->unverified()->create(['name' => 'Lia Santos', 'email' => 'lia@example.ph']);
    }

    private function audited(string $action): AdminAction
    {
        return AdminAction::query()->where('action', $action)->latest('id')->firstOrFail();
    }

    public function test_a_password_reset_link_is_sent_and_audited(): void
    {
        $this->actingAs($this->admin)->post(route('admin.clients.reset-link', $this->client))
            ->assertRedirect(route('admin.clients.show', $this->client))->assertSessionHas('success', 'A password reset link is on its way to lia@example.ph.');

        Notification::assertSentTo($this->client, ResetPassword::class);
        $row = $this->audited('password.reset_link');
        $this->assertSame([$this->admin->id, $this->client->id, 'lia@example.ph'], [$row->admin_id, $row->target_user_id, $row->target_email]);
    }

    public function test_a_new_password_is_set_and_the_email_never_carries_it(): void
    {
        $this->actingAs($this->admin)->post(route('admin.clients.password', $this->client), ['password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password', null, 'password');

        $this->actingAs($this->admin)->post(route('admin.clients.password', $this->client), [
            'password' => 'Brand-New-Pass-42', 'password_confirmation' => 'Brand-New-Pass-42', 'notify' => '1',
        ])->assertSessionHas('success');

        $this->assertTrue(Hash::check('Brand-New-Pass-42', $this->client->fresh()->password));
        Mail::assertQueued(PasswordChangedMail::class, function (PasswordChangedMail $mail) {
            $this->assertStringNotContainsString('Brand-New-Pass-42', $mail->render());

            return $mail->hasTo('lia@example.ph');
        });
        $row = $this->audited('password.set');
        $this->assertSame(['notified' => true], $row->details);
        $this->assertStringNotContainsString('Brand-New-Pass-42', AdminAction::query()->get()->toJson());

        // An admin's own password is changed in Settings.
        $this->actingAs($this->admin)->post(route('admin.clients.password', $this->admin), ['password' => 'Brand-New-Pass-42', 'password_confirmation' => 'Brand-New-Pass-42'])
            ->assertSessionHas('error', 'Change your own password in Settings.');
    }

    public function test_a_one_time_sign_in_link_works_once_and_sends_are_limited(): void
    {
        $this->actingAs($this->admin)->post(route('admin.clients.sign-in-link', $this->client))->assertSessionHas('success');

        $url = null;
        Mail::assertQueued(SignInLinkMail::class, function (SignInLinkMail $mail) use (&$url) {
            $url = $mail->url;

            return $mail->hasTo('lia@example.ph') && $mail->minutes === 30;
        });
        $this->assertNotNull($url);
        $this->audited('signin.link');

        auth()->logout();
        $this->get($url)->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->client);
        $this->assertNotNull($this->client->fresh()->email_verified_at);

        auth()->logout();
        $this->get($url)->assertRedirect(route('login'));
        $this->assertGuest();
        $this->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();

        // Three link e-mails per account per 10 minutes.
        $this->actingAs($this->admin)->post(route('admin.clients.sign-in-link', $this->client))->assertSessionHas('success');
        $this->actingAs($this->admin)->post(route('admin.clients.sign-in-link', $this->client))->assertSessionHas('success');
        $this->actingAs($this->admin)->post(route('admin.clients.sign-in-link', $this->client))->assertSessionHas('error');
        Mail::assertQueuedCount(3);
    }

    public function test_an_expired_sign_in_link_is_refused(): void
    {
        $this->actingAs($this->admin)->post(route('admin.clients.sign-in-link', $this->client));
        $url = null;
        Mail::assertQueued(SignInLinkMail::class, function (SignInLinkMail $mail) use (&$url) {
            $url = $mail->url;

            return true;
        });

        auth()->logout();
        $this->travel(31)->minutes();
        $this->get($url)->assertForbidden();
        $this->assertGuest();
    }

    public function test_verify_email_plan_and_webinar_time(): void
    {
        $this->actingAs($this->admin)->post(route('admin.clients.verify-email', $this->client))->assertSessionHas('success', 'lia@example.ph is now verified.');
        $this->assertTrue($this->client->fresh()->hasVerifiedEmail());
        $this->audited('email.verified');

        $ends = now()->addMonth()->toDateString();
        $this->actingAs($this->admin)->post(route('admin.clients.plan', $this->client), ['plan' => 'starter', 'ends_at' => $ends, 'reason' => 'Comped for the outage'])
            ->assertSessionHas('success');
        $this->assertSame('starter', $this->client->fresh()->planKey());
        $plan = $this->audited('plan.set');
        $this->assertSame(['plan' => 'starter', 'endsAt' => $ends], $plan->details['after']);
        $this->assertSame('Comped for the outage', $plan->details['reason']);
        $this->actingAs($this->admin)->post(route('admin.clients.plan', $this->client), ['plan' => 'starter', 'reason' => 'x'])
            ->assertSessionHasErrors('ends_at', null, 'plan');

        $this->actingAs($this->admin)->post(route('admin.clients.webinar-time', $this->client), ['hours' => 2.5, 'valid_days' => 30, 'reason' => 'Goodwill'])
            ->assertSessionHas('success', 'Added 2 hr 30 min of webinar time (valid for 30 days).');
        $this->assertSame(150, $this->audited('webinar-time.changed')->details['changedMinutes']);
        $this->actingAs($this->admin)->post(route('admin.clients.webinar-time', $this->client), ['hours' => -1, 'reason' => 'Mistake'])->assertSessionHas('success', 'Took off 1 hour.');
        $this->assertSame(-60, $this->audited('webinar-time.changed')->details['changedMinutes']);
        foreach ([0, 0.3] as $hours) {
            $this->actingAs($this->admin)->post(route('admin.clients.webinar-time', $this->client), ['hours' => $hours, 'reason' => 'x'])->assertSessionHasErrors('hours', null, 'time');
        }
    }

    public function test_status_goes_to_ds_axis_first(): void
    {
        $this->actingAs($this->admin)->post(route('admin.clients.status', $this->client), ['status' => 'suspended', 'reason' => 'Chargeback'])
            ->assertSessionHas('success');
        $this->assertTrue($this->client->fresh()->isSuspended());
        $this->audited('status.suspended');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/admin/clients/'.$this->client->axisRef().'/status')
            && $request['status'] === 'suspended' && $request['by']['name'] === 'Mia Reyes');

        // DS AXIS says no: nothing changes here.
        $this->axisClientStatusCode = 500;
        $this->actingAs($this->admin)->post(route('admin.clients.status', $this->client), ['status' => 'active', 'reason' => 'Sorted'])
            ->assertSessionHas('error');
        $this->assertTrue($this->client->fresh()->isSuspended());

        $this->actingAs($this->admin)->post(route('admin.clients.status', $this->admin), ['status' => 'suspended', 'reason' => 'x'])
            ->assertSessionHas('error', 'You can\'t suspend your own account.');
    }

    public function test_admin_rights_are_granted_and_revoked_but_never_the_last_or_your_own(): void
    {
        $this->actingAs($this->admin)->post(route('admin.clients.admin', $this->admin), ['make' => 0])
            ->assertSessionHas('error', 'You can\'t revoke your own admin rights. Ask another admin.');

        $this->actingAs($this->admin)->post(route('admin.clients.admin', $this->client), ['make' => 1])->assertSessionHas('success', 'Lia Santos is now an admin.');
        $this->assertTrue($this->client->fresh()->is_admin);
        $this->audited('admin.granted');

        $this->actingAs($this->admin)->post(route('admin.clients.admin', $this->client), ['make' => 0, 'back' => 'admins'])
            ->assertRedirect(route('admin.admins.index'))->assertSessionHas('success');
        $this->assertFalse($this->client->fresh()->is_admin);
        $this->audited('admin.revoked');

        // The last admin (revoked by DS AXIS, say) is kept.
        $other = User::factory()->admin()->create();
        $this->actingAs($other)->post(route('admin.clients.admin', $this->admin), ['make' => 0])->assertSessionHas('success');
        $this->actingAs($this->admin->fresh())->get(route('admin.dashboard'))->assertForbidden();
        $this->assertSame(1, User::query()->where('is_admin', true)->count());

        $this->actingAs($this->admin)->post(route('admin.admins.store'), ['email' => 'nobody@example.ph']);
        $this->actingAs($other)->post(route('admin.admins.store'), ['email' => 'lia@example.ph'])->assertSessionHas('success');
        $this->assertTrue($this->client->fresh()->is_admin);
    }

    public function test_delete_needs_the_typed_email_and_never_yourself(): void
    {
        $this->actingAs($this->admin)->delete(route('admin.clients.destroy', $this->client), ['confirm_email' => 'wrong@example.ph'])
            ->assertSessionHasErrors('confirm_email', null, 'delete');
        $this->assertSame('lia@example.ph', $this->client->fresh()->email);

        $this->actingAs($this->admin)->delete(route('admin.clients.destroy', $this->admin), ['confirm_email' => $this->admin->email])
            ->assertSessionHasErrors('confirm_email', null, 'delete');

        $this->actingAs($this->admin)->delete(route('admin.clients.destroy', $this->client), ['confirm_email' => 'LIA@example.ph'])
            ->assertRedirect(route('admin.clients.index'))->assertSessionHas('success', 'The account lia@example.ph was deleted.');
        $this->assertStringEndsWith('@meetly.invalid', $this->client->fresh()->email);
        $row = $this->audited('account.deleted');
        $this->assertSame('lia@example.ph', $row->details['email']);

        // Nothing more can be done to a deleted account.
        $this->actingAs($this->admin)->post(route('admin.clients.verify-email', $this->client))->assertSessionHas('error', 'This account was deleted.');
    }

    public function test_the_audit_log_lists_what_was_done(): void
    {
        $this->actingAs($this->admin)->post(route('admin.clients.verify-email', $this->client));
        $this->actingAs($this->admin)->post(route('admin.clients.reset-link', $this->client));

        $this->actingAs($this->admin)->get(route('admin.audit'))->assertOk()->assertSee('Lia Santos')->assertSee('Sent a password reset link')->assertSee('By Mia Reyes');
        $this->actingAs($this->admin)->get(route('admin.audit', ['action' => 'email.verified']))->assertOk()->assertSee('Marked the e-mail verified')->assertDontSee('Sent a password reset link</p>', false);
        $this->actingAs($this->admin)->get(route('admin.clients.show', $this->client))->assertOk()->assertSee('Mia Reyes');
    }
}
