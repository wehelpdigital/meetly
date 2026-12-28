<?php

namespace Tests\Feature\Account;

use App\Models\User;
use App\Support\Theme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_are_light_until_someone_chooses(): void
    {
        $this->assertSame('light', User::factory()->create()->fresh()->theme);

        $this->assertLight($this->get(route('home'))->assertOk());
        $this->assertLight($this->get(route('login'))->assertOk());
        $this->assertLight($this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk());
    }

    public function test_a_guest_choice_is_kept_in_the_cookie(): void
    {
        $this->postJson(route('theme.update'), ['theme' => 'dark'])
            ->assertOk()
            ->assertExactJson(['theme' => 'dark'])
            ->assertPlainCookie(Theme::COOKIE, 'dark');
    }

    public function test_the_cookie_turns_the_public_site_and_the_sign_in_pages_dark(): void
    {
        $this->assertDark($this->withUnencryptedCookie(Theme::COOKIE, 'dark')->get(route('home'))->assertOk());
        $this->assertDark($this->withUnencryptedCookie(Theme::COOKIE, 'dark')->get(route('login'))->assertOk());
        $this->assertDark($this->withUnencryptedCookie(Theme::COOKIE, 'dark')->get('/no-such-page')->assertNotFound());
    }

    public function test_system_leaves_the_choice_to_the_device(): void
    {
        $html = $this->withUnencryptedCookie(Theme::COOKIE, 'system')->get(route('home'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<html[^>]*data-theme="system"/', $html);
        $this->assertDoesNotMatchRegularExpression('/<html[^>]*class="[^"]*\bdark\b/', $html);
        $this->assertStringContainsString('prefers-color-scheme: dark', $html);
    }

    public function test_a_signed_in_choice_is_saved_on_the_account(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('theme.update'), ['theme' => 'dark'])
            ->assertOk()
            ->assertPlainCookie(Theme::COOKIE, 'dark');

        $this->assertSame('dark', $user->fresh()->theme);
        $this->assertDark($this->actingAs($user->fresh())->get(route('dashboard'))->assertOk());
    }

    public function test_the_account_choice_wins_over_the_cookie(): void
    {
        $user = User::factory()->create(['theme' => 'dark']);

        $this->assertDark($this->actingAs($user)->withUnencryptedCookie(Theme::COOKIE, 'light')->get(route('settings.index'))->assertOk());
    }

    public function test_an_unknown_look_is_refused(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('theme.update'), ['theme' => 'purple'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('theme');

        $this->assertSame('light', $user->fresh()->theme);
    }

    public function test_without_script_the_form_goes_back_to_its_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->from(route('settings.index'))->post(route('theme.update'), ['theme' => 'system'])
            ->assertRedirect(route('settings.index'))
            ->assertSessionHas('status', 'Appearance saved.')
            ->assertPlainCookie(Theme::COOKIE, 'system');

        $this->assertSame('system', $user->fresh()->theme);
    }

    public function test_settings_and_the_account_menu_offer_the_choice(): void
    {
        $this->actingAs(User::factory()->create(['theme' => 'dark']))->get(route('settings.index'))
            ->assertOk()
            ->assertSee('id="appearance"', false)
            ->assertSee('role="radiogroup"', false)
            ->assertSee('aria-checked="true"', false);
    }

    public function test_the_video_editor_stays_dark_whatever_the_choice(): void
    {
        $user = User::factory()->create(['theme' => 'light']);

        $editor = $this->actingAs($user)->get(route('editor', ['frame' => 1]))->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/<html[^>]*data-theme=/', $editor);
    }

    private function assertLight(TestResponse $response): void
    {
        $html = $response->getContent();

        $this->assertMatchesRegularExpression('/<html[^>]*data-theme="light"/', $html);
        $this->assertDoesNotMatchRegularExpression('/<html[^>]*class="[^"]*\bdark\b/', $html);
    }

    private function assertDark(TestResponse $response): void
    {
        $html = $response->getContent();

        $this->assertMatchesRegularExpression('/<html[^>]*class="[^"]*\bdark\b[^"]*"[^>]*data-theme="dark"/', $html);
    }
}
