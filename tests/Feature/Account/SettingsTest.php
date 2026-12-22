<?php

namespace Tests\Feature\Account;

use App\Models\User;
use App\Support\JoinBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Storage::fake(config('filesystems.default'));
    }

    public function test_the_settings_page_renders(): void
    {
        $this->actingAs(User::factory()->create())->get(route('settings.index'))
            ->assertOk()
            ->assertSee('Profile')
            ->assertSee('Brand')
            ->assertSee('Colour theme')
            ->assertSee('Delete account');
    }

    public function test_where_recordings_are_saved_is_a_tab_of_the_settings_page(): void
    {
        $this->actingAs(User::factory()->create())->get(route('settings.index'))
            ->assertOk()
            ->assertSee('id="recordings"', false)
            ->assertSee('Save recordings to Google Drive or Dropbox')
            ->assertSee('data-cloud-settings-panel', false);

        $this->get(route('cloud.index'))->assertOk()
            ->assertSee("tab: 'recordings'", false)
            ->assertSee('Profile');
    }

    public function test_the_brand_keeps_a_theme_a_page_style_and_the_join_pages_switch(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('settings.brand'), [
            'brand_name' => 'Acme Coaching', 'primary' => '#0B6BCB', 'accent' => '#22C3B5',
            'theme' => 'ocean', 'page_style' => 'dark', 'join_pages' => 1,
        ])->assertRedirect(route('settings.index').'#brand');

        $brand = $user->fresh()->brandSettings();
        $this->assertSame('ocean', $brand['theme']);
        $this->assertSame('dark', $brand['pageStyle']);
        $this->assertTrue($brand['joinPages']);

        $guestBrand = JoinBrand::for($user->fresh());
        $this->assertSame('#0B6BCB', $guestBrand['primary']);
        $this->assertSame('#FFFFFF', $guestBrand['primaryInk']);
        $this->assertNull(JoinBrand::for(User::factory()->create(['brand' => ['joinPages' => false] + $brand])), 'Switched off, the join pages keep Meetly’s look');
    }

    public function test_the_goodbye_screen_picture_is_saved(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $form = ['brand_name' => 'Acme Coaching', 'primary' => '#6E5BFF', 'accent' => '#FF5C4D'];

        $this->actingAs($user)->get(route('settings.index'))->assertOk()->assertSee('Goodbye screen')->assertSee('data-goodbye="heart"', false);
        $this->assertSame('door', $user->brandSettings()['goodbye'], 'Meetly’s door until the host picks');

        $this->actingAs($user)->put(route('settings.brand'), $form + ['goodbye' => 'heart'])->assertSessionHasNoErrors();
        $this->assertSame('heart', $user->fresh()->brandSettings()['goodbye']);

        $this->actingAs($user)->put(route('settings.brand'), $form + ['goodbye' => 'logo'])->assertSessionHasNoErrors();
        $this->assertSame('logo', $user->fresh()->brandSettings()['goodbye']);

        $this->actingAs($user)->put(route('settings.brand'), $form + ['goodbye' => 'skull'])->assertSessionHasErrorsIn('brand', 'goodbye');
        $this->assertSame('logo', $user->fresh()->brandSettings()['goodbye']);
    }

    public function test_the_profile_and_photo_can_be_changed(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('settings.profile'), [
            'name' => 'Carlo Mendoza',
            'email' => 'carlo@example.com',
            'phone' => '0917 123 4567',
            'avatar' => UploadedFile::fake()->image('me.jpg', 200, 200),
        ])->assertRedirect(route('settings.index'))->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertSame('Carlo Mendoza', $user->name);
        $this->assertSame('carlo@example.com', $user->email);
        $this->assertNotNull($user->avatar_path);
        Storage::disk(config('filesystems.default'))->assertExists($user->avatar_path);
    }

    public function test_the_password_needs_the_current_one(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('settings.password'), [
            'current_password' => 'wrong',
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])->assertSessionHasErrorsIn('password', 'current_password');

        $this->actingAs($user)->put(route('settings.password'), [
            'current_password' => 'password',
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('new-password-1', $user->fresh()->password));
    }

    public function test_the_studio_brand_is_saved(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('settings.brand'), [
            'brand_name' => 'Acme Weekly',
            'tagline' => 'Every Monday',
            'primary' => '#112233',
            'accent' => '#ff00aa',
        ])->assertSessionHasNoErrors();

        $brand = $user->fresh()->brandSettings();
        $this->assertSame('Acme Weekly', $brand['name']);
        $this->assertSame('#FF00AA', $brand['accent']);

        $this->actingAs($user)->put(route('settings.brand'), ['primary' => 'red', 'accent' => '#000000'])
            ->assertSessionHasErrorsIn('brand', 'primary');
    }

    public function test_deleting_the_account_anonymises_it_and_signs_out(): void
    {
        $user = User::factory()->create(['email' => 'gone@example.com']);

        $this->actingAs($user)->delete(route('settings.destroy'), ['password' => 'password', 'confirm' => 'delete'])
            ->assertSessionHasErrorsIn('delete', 'confirm');

        $this->actingAs($user)->delete(route('settings.destroy'), ['password' => 'password', 'confirm' => 'DELETE'])
            ->assertRedirect(route('home'));

        $this->assertGuest();
        $user->refresh();
        $this->assertSame('Deleted account', $user->name);
        $this->assertNotSame('gone@example.com', $user->email);
        $this->assertTrue($user->isSuspended());
    }
}
