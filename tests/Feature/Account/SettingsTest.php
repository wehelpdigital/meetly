<?php

namespace Tests\Feature\Account;

use App\Models\User;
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
            ->assertSee('Studio brand')
            ->assertSee('Delete account');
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
