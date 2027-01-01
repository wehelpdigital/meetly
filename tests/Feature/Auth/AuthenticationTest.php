<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    public function test_the_auth_pages_render(): void
    {
        $this->get(route('register'))->assertOk()->assertSee('Create', false);
        $this->get(route('login'))->assertOk();
        $this->get(route('password.request'))->assertOk();
    }

    public function test_the_log_in_and_sign_up_pages_link_to_each_other_beside_the_logo(): void
    {
        $this->get(route('login'))->assertOk()->assertSeeInOrder(['LemonJuice.io home', 'href="'.route('register').'"', 'Welcome back'], false);
        $this->get(route('register'))->assertOk()->assertSeeInOrder(['LemonJuice.io home', 'href="'.route('login').'"', 'Create your free account</h1>'], false);
    }

    public function test_a_visitor_can_register_on_the_free_plan(): void
    {
        $response = $this->post(route('register'), [
            'name' => 'Maria Santos',
            'email' => 'maria@example.com',
            'password' => 'a-good-password',
            'password_confirmation' => 'a-good-password',
            'terms' => '1',
        ]);

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();

        $user = User::where('email', 'maria@example.com')->firstOrFail();
        $this->assertSame('free', $user->planKey());
        $this->assertSame('active', $user->status);
        $this->assertNotNull($user->email_verified_at, 'Without MEETLY_VERIFY_EMAIL the email counts as verified.');
    }

    public function test_choosing_a_plan_before_signing_up_leads_to_checkout(): void
    {
        $this->get(route('register', ['plan' => 'starter']))->assertOk();

        $response = $this->post(route('register'), [
            'name' => 'Jun Cruz',
            'email' => 'jun@example.com',
            'password' => 'a-good-password',
            'password_confirmation' => 'a-good-password',
            'terms' => '1',
        ]);

        $response->assertRedirect(route('billing.index', ['plan' => 'starter']).'#plans');
    }

    public function test_registration_needs_the_terms_and_a_unique_email(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->post(route('register'), [
            'name' => 'Someone',
            'email' => 'taken@example.com',
            'password' => 'a-good-password',
            'password_confirmation' => 'a-good-password',
        ])->assertSessionHasErrors(['email', 'terms']);

        $this->assertGuest();
    }

    public function test_a_user_can_log_in_and_out(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->post(route('login'), ['email' => 'ana@example.com', 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);

        $this->post(route('logout'))->assertRedirect(route('home'));
        $this->assertGuest();
    }

    public function test_a_wrong_password_is_refused(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);

        $this->post(route('login'), ['email' => 'ana@example.com', 'password' => 'not-it'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->get(route('billing.index'))->assertRedirect(route('login'));
    }

    public function test_signed_in_users_skip_the_login_page(): void
    {
        $this->actingAs(User::factory()->create())->get(route('login'))->assertRedirect(route('dashboard'));
    }
}
