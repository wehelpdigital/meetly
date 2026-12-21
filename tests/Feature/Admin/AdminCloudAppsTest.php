<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAction;
use App\Models\CloudApp;
use App\Models\CloudDrive;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Admin › Cloud saving: Meetly's own Google project and Dropbox app, set up
 * once with the steps on the page. Secrets stay encrypted and are never shown
 * again; a new app disconnects the accounts of the old one.
 */
class AdminCloudAppsTest extends TestCase
{
    use RefreshDatabase;

    private const GOOGLE_ID = '123456789012-meetly.apps.googleusercontent.com';

    public function test_only_admins_open_it(): void
    {
        $customer = User::factory()->create();

        $this->actingAs($customer)->get(route('admin.cloud.index'))->assertForbidden();
        $this->put(route('admin.cloud.update', 'google'), ['google_client_id' => self::GOOGLE_ID, 'google_client_secret' => 'x'])->assertForbidden();
        $this->assertSame(0, CloudApp::count());
    }

    public function test_the_page_has_the_steps_and_the_addresses_to_paste(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.cloud.index'))->assertOk()
            ->assertSee(route('cloud.callback', 'google'))
            ->assertSee(route('cloud.callback', 'dropbox'))
            ->assertSee('https://www.googleapis.com/auth/drive.file')
            ->assertSee('files.content.write')
            ->assertSee('Not set up');
    }

    public function test_saving_the_google_project_keeps_the_secret_encrypted_and_logs_it(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put(route('admin.cloud.update', 'google'), ['google_client_id' => self::GOOGLE_ID, 'google_client_secret' => 'GOCSPX-secret'])
            ->assertRedirect(route('admin.cloud.index').'#google')->assertSessionHas('success');

        $app = CloudApp::sole();
        $this->assertSame(['google', self::GOOGLE_ID, 'GOCSPX-secret'], [$app->provider, $app->client_id, $app->client_secret]);
        $this->assertNotSame('GOCSPX-secret', DB::table('cloud_apps')->value('client_secret'));
        $this->get(route('admin.cloud.index'))->assertDontSee('GOCSPX-secret');
        $this->assertSame('cloud-app.saved', AdminAction::sole()->action);
        $this->assertArrayNotHasKey('client_secret', (array) AdminAction::sole()->details);
    }

    /** @return array<string, array{string, array<string, string>, string}> */
    public static function wrongDetails(): array
    {
        return [
            'not a Google Client ID' => ['google', ['google_client_id' => '123456', 'google_client_secret' => 'x'], 'google_client_id'],
            'not a Dropbox App key' => ['dropbox', ['dropbox_client_id' => 'has spaces in it', 'dropbox_client_secret' => 'x'], 'dropbox_client_id'],
            'a new app without its secret' => ['dropbox', ['dropbox_client_id' => 'abcdefghij12345'], 'dropbox_client_secret'],
        ];
    }

    /** @param  array<string, string>  $input */
    #[DataProvider('wrongDetails')]
    public function test_details_that_cannot_be_right_are_refused(string $provider, array $input, string $field): void
    {
        $this->actingAs(User::factory()->admin()->create())->put(route('admin.cloud.update', $provider), $input)
            ->assertSessionHasErrorsIn($provider, [$field]);
        $this->assertSame(0, CloudApp::count());
    }

    public function test_the_secret_may_stay_empty_for_the_same_app(): void
    {
        $app = CloudApp::factory()->dropbox()->create(['client_secret' => 'kept']);
        $drive = CloudDrive::factory()->dropbox()->create();

        $this->actingAs(User::factory()->admin()->create())->put(route('admin.cloud.update', 'dropbox'), ['dropbox_client_id' => $app->client_id, 'dropbox_client_secret' => ''])
            ->assertSessionHasNoErrors();

        $this->assertSame('kept', $app->fresh()->client_secret);
        $this->assertTrue($drive->exists(), 'The accounts stay connected.');
        $this->assertSame(1, CloudDrive::count());
    }

    public function test_a_new_app_disconnects_the_accounts_of_the_old_one(): void
    {
        CloudDrive::factory()->count(2)->create();
        CloudDrive::factory()->dropbox()->create();

        $this->actingAs(User::factory()->admin()->create())->put(route('admin.cloud.update', 'google'), ['google_client_id' => self::GOOGLE_ID, 'google_client_secret' => 'new'])
            ->assertSessionHas('success', fn (string $m) => str_contains($m, '2 accounts were connected through the old app'));

        $this->assertSame(['dropbox'], CloudDrive::pluck('provider')->all());
    }

    public function test_switching_a_provider_off_disconnects_its_accounts(): void
    {
        CloudDrive::factory()->create();
        CloudDrive::factory()->dropbox()->create();

        $this->actingAs(User::factory()->admin()->create())->delete(route('admin.cloud.destroy', 'google'))->assertSessionHas('success');

        $this->assertSame(['dropbox'], CloudApp::pluck('provider')->all());
        $this->assertSame(['dropbox'], CloudDrive::pluck('provider')->all());
        $this->assertSame('cloud-app.removed', AdminAction::sole()->action);
    }
}
