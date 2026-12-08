<?php

namespace Tests\Feature\Api;

use App\Mail\PasswordChangedMail;
use App\Mail\SignInLinkMail;
use App\Models\AdminAction;
use App\Models\AxisEvent;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

class AxisAccountTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    private const BY = ['name' => 'Ana Cruz', 'email' => 'ana@dsaxis.test'];

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        Notification::fake();
        $this->linkAxis();
        $this->client = User::factory()->unverified()->create(['name' => 'Lia Santos', 'email' => 'lia@example.ph']);
    }

    private function uri(string $action, ?User $user = null): string
    {
        return '/api/axis/v1/clients/'.($user ?? $this->client)->axisRef().'/'.$action;
    }

    public function test_only_signed_calls_are_taken(): void
    {
        $this->postJson($this->uri('verify-email'), ['by' => self::BY])->assertUnauthorized();
        $this->axisPost($this->uri('verify-email'), ['by' => self::BY], 'wrong-secret')->assertUnauthorized();
        $this->axisPost($this->uri('verify-email'), ['by' => self::BY], null, time() - 3600)->assertUnauthorized();
        $this->axisPost('/api/axis/v1/clients/'.$this->client->axisRef().'/explode', ['by' => self::BY])->assertNotFound();
        $this->axisPost('/api/axis/v1/clients/u_999999/verify-email', ['by' => self::BY])->assertNotFound();
        $this->axisPost($this->uri('verify-email'), [])->assertStatus(422);
        $this->assertNull($this->client->fresh()->email_verified_at);
    }

    public function test_each_account_action_from_ds_axis(): void
    {
        $this->axisPost($this->uri('password-reset-link'), ['by' => self::BY])->assertOk()
            ->assertJsonPath('data.action', 'password-reset-link')->assertJsonPath('data.message', 'A password reset link is on its way to lia@example.ph.');
        Notification::assertSentTo($this->client, ResetPassword::class);

        $this->axisPost($this->uri('sign-in-link'), ['by' => self::BY])->assertOk();
        Mail::assertQueued(SignInLinkMail::class, fn (SignInLinkMail $mail) => $mail->hasTo('lia@example.ph'));

        $this->axisPost($this->uri('verify-email'), ['by' => self::BY])->assertOk()->assertJsonPath('data.account.emailVerified', true);

        $this->axisPost($this->uri('admin'), ['by' => self::BY, 'make' => true])->assertOk()->assertJsonPath('data.account.isAdmin', true);
        $this->assertTrue($this->client->fresh()->is_admin);
        // The last admin stays.
        $this->axisPost($this->uri('admin'), ['by' => self::BY, 'make' => false])->assertStatus(422);
        $this->assertTrue($this->client->fresh()->is_admin);

        $row = AdminAction::query()->where('action', 'admin.granted')->firstOrFail();
        $this->assertNull($row->admin_id);
        $this->assertSame(['name' => 'Ana Cruz', 'email' => 'ana@dsaxis.test', 'via' => 'axis'], $row->details['by']);
        $this->assertSame('DS AXIS (Ana Cruz)', $row->actorLabel());
    }

    public function test_a_password_from_ds_axis_is_set_and_never_kept(): void
    {
        $this->axisPost($this->uri('verify-email'), ['by' => self::BY, 'password' => 'Sneaky-Pass-123'])->assertStatus(422);
        $this->axisPost($this->uri('password'), ['by' => self::BY, 'password' => 'short'])->assertStatus(422);

        $this->axisPost($this->uri('password'), ['by' => self::BY, 'password' => 'Brand-New-Pass-42', 'notify' => true])->assertOk()
            ->assertJsonMissingPath('data.password');
        $this->assertTrue(Hash::check('Brand-New-Pass-42', $this->client->fresh()->password));
        Mail::assertQueued(PasswordChangedMail::class);
        $this->assertSame(['notified' => true, 'by' => ['name' => 'Ana Cruz', 'email' => 'ana@dsaxis.test', 'via' => 'axis']],
            AdminAction::query()->where('action', 'password.set')->firstOrFail()->details);
        $this->assertStringNotContainsString('Brand-New-Pass-42', AdminAction::query()->get()->toJson());
        $this->assertSame(0, AxisEvent::query()->count());
    }

    public function test_delete_from_ds_axis_needs_the_email(): void
    {
        $this->axisPost($this->uri('delete'), ['by' => self::BY, 'confirmEmail' => 'other@example.ph'])->assertStatus(422);
        $this->assertSame('lia@example.ph', $this->client->fresh()->email);

        $this->axisPost($this->uri('delete'), ['by' => self::BY, 'confirmEmail' => 'lia@example.ph'])->assertOk()->assertJsonPath('data.account.deleted', true);
        $this->assertStringEndsWith('@meetly.invalid', $this->client->fresh()->email);
        $this->axisPost($this->uri('verify-email'), ['by' => self::BY])->assertStatus(410);
    }

    public function test_the_client_answer_carries_the_account_state(): void
    {
        $this->axisGet('/api/axis/v1/clients/'.$this->client->axisRef())->assertOk()
            ->assertJsonPath('data.account', ['isAdmin' => false, 'emailVerified' => false, 'deleted' => false]);
    }
}
