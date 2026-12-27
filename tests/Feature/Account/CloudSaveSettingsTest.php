<?php

namespace Tests\Feature\Account;

use App\Models\CloudApp;
use App\Models\CloudDrive;
use App\Models\User;
use App\Services\Cloud\GoogleDrive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Settings › Recordings: every plan connects one Google Drive or Dropbox,
 * through Meetly's own app (set up by an admin), keeps its access encrypted,
 * and can switch saving off or disconnect.
 */
class CloudSaveSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get(route('cloud.index'))->assertRedirect(route('login'));
    }

    public function test_it_is_not_offered_until_an_admin_sets_it_up(): void
    {
        $this->actingAs(User::factory()->create())->get(route('cloud.index'))->assertOk()
            ->assertSee('Not available yet')
            ->assertDontSee('data-connect', false);
        $this->get(route('cloud.connect', 'google'))->assertRedirect(route('cloud.index'))->assertSessionHas('error');
    }

    public function test_a_free_account_is_sent_to_google_asking_only_for_the_files_meetly_makes(): void
    {
        $app = CloudApp::factory()->create();
        CloudApp::factory()->dropbox()->create();

        $this->actingAs(User::factory()->create())->get(route('cloud.index'))->assertOk()
            ->assertSee('data-connect="google"', false)
            ->assertSee('data-connect="dropbox"', false);
        $url = (string) $this->get(route('cloud.connect', 'google'))->headers->get('Location');

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(
            [$app->client_id, route('cloud.callback', 'google'), GoogleDrive::SCOPE, 'offline', session('cloud.state.google')],
            [$query['client_id'], $query['redirect_uri'], $query['scope'], $query['access_type'], $query['state']],
        );
    }

    public function test_connecting_google_drive_keeps_lasting_access_encrypted_and_makes_the_folder(): void
    {
        CloudApp::factory()->create(['client_secret' => 'the-secret']);
        $this->fakeGoogle();

        $this->signedInFrom('google')->assertRedirect(route('cloud.index'))->assertSessionHas('success');

        $drive = CloudDrive::sole();
        $this->assertSame(['google', 'ana@example.com', 'Ana Cruz', 'folder-123456', 'ya29.new', '1//lasting', true],
            [$drive->provider, $drive->account_email, $drive->account_name, $drive->folder_id, $drive->access_token, $drive->refresh_token, $drive->auto_save]);
        $this->assertNotSame('1//lasting', DB::table('cloud_drives')->value('refresh_token'), 'The token is kept encrypted.');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://oauth2.googleapis.com/token' && $r['client_secret'] === 'the-secret' && $r['code'] === 'the-code' && $r['redirect_uri'] === route('cloud.callback', 'google'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), 'drive/v3/files') && $r['name'] === 'LemonJuice recordings' && $r['mimeType'] === 'application/vnd.google-apps.folder');
    }

    public function test_google_without_the_permission_to_save_connects_nothing(): void
    {
        CloudApp::factory()->create();
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.new', 'refresh_token' => '1//lasting', 'expires_in' => 3599, 'scope' => 'openid'])]);

        $this->signedInFrom('google')->assertSessionHas('error', fn (string $message) => str_contains($message, 'permission to save files'));
        $this->assertSame(0, CloudDrive::count());
    }

    public function test_connecting_dropbox_keeps_whose_it_is(): void
    {
        CloudApp::factory()->dropbox()->create();
        $this->fakeDropbox();

        $this->signedInFrom('dropbox')->assertSessionHas('success');

        $drive = CloudDrive::sole();
        $this->assertSame(['dropbox', 'ben@example.com', 'Ben Reyes', null], [$drive->provider, $drive->account_email, $drive->account_name, $drive->folder_id]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'users/get_current_account') && $r->body() === 'null' && $r->hasHeader('Authorization', 'Bearer sl.new'));
    }

    public function test_a_sign_in_that_was_not_started_here_connects_nothing(): void
    {
        CloudApp::factory()->create();

        $this->actingAs(User::factory()->create())->withSession(['cloud.state.google' => 'mine'])
            ->get(route('cloud.callback', ['provider' => 'google', 'state' => 'theirs', 'code' => 'the-code']))
            ->assertRedirect(route('cloud.index'))->assertSessionHas('error');
        $this->assertSame(0, CloudDrive::count());
    }

    public function test_saying_no_at_google_explains_itself(): void
    {
        CloudApp::factory()->create();

        $this->actingAs(User::factory()->create())->withSession(['cloud.state.google' => 'st'])
            ->get(route('cloud.callback', ['provider' => 'google', 'state' => 'st', 'error' => 'access_denied']))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'needs your permission'));
        $this->assertSame(0, CloudDrive::count());
    }

    public function test_an_account_on_hold_cannot_connect(): void
    {
        CloudApp::factory()->create();

        $this->actingAs(User::factory()->suspended()->create())->get(route('cloud.connect', 'google'))
            ->assertRedirect(route('cloud.index'))->assertSessionHas('error');
    }

    public function test_connecting_dropbox_instead_ends_meetlys_access_to_the_drive(): void
    {
        $drive = CloudDrive::factory()->create(['auto_save' => false]);
        CloudApp::factory()->dropbox()->create();
        $this->fakeDropbox(['oauth2.googleapis.com/revoke' => Http::response()]);

        $this->signedInFrom('dropbox', $drive->user)->assertSessionHas('success');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://oauth2.googleapis.com/revoke' && $r['token'] === $drive->refresh_token);
        $now = CloudDrive::sole();
        $this->assertSame(['dropbox', null, false], [$now->provider, $now->folder_id, $now->auto_save], 'One place at a time; saving stays as it was set.');
    }

    public function test_the_same_google_account_connected_again_keeps_its_access(): void
    {
        $drive = CloudDrive::factory()->create(['account_email' => 'Ana@Example.com']);
        $this->fakeGoogle();

        $this->signedInFrom('google', $drive->user)->assertSessionHas('success');

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'revoke'));
        $this->assertSame('1//lasting', CloudDrive::sole()->refresh_token);
    }

    public function test_saving_can_be_switched_off_and_on(): void
    {
        $drive = CloudDrive::factory()->create();

        $this->actingAs($drive->user)->put(route('cloud.update'), ['auto_save' => '0'])->assertSessionHas('success');
        $this->assertFalse($drive->fresh()->auto_save);
        $this->put(route('cloud.update'), ['auto_save' => '1']);
        $this->assertTrue($drive->fresh()->auto_save);
    }

    public function test_disconnecting_ends_meetlys_access(): void
    {
        $drive = CloudDrive::factory()->dropbox()->create();
        Http::fake(['api.dropboxapi.com/2/auth/token/revoke' => Http::response('null')]);

        $this->actingAs($drive->user)->get(route('cloud.index'))->assertOk()->assertSee('Connected to Dropbox')->assertSee($drive->account_email);
        $this->delete(route('cloud.destroy'))->assertRedirect(route('cloud.index'))->assertSessionHas('success');

        $this->assertSame(0, CloudDrive::count());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'auth/token/revoke') && $r->hasHeader('Authorization', 'Bearer '.$drive->access_token));
    }

    public function test_a_connection_through_an_app_that_was_replaced_counts_as_none(): void
    {
        CloudApp::factory()->create();
        $drive = CloudDrive::factory()->create(['client_id' => 'old-project.apps.googleusercontent.com']);

        $this->actingAs($drive->user)->get(route('cloud.index'))->assertOk()
            ->assertDontSee('Connected to Google Drive')
            ->assertSee('data-connect="google"', false);
    }

    public function test_deleting_the_account_deletes_the_connection(): void
    {
        $drive = CloudDrive::factory()->create();

        $drive->user->delete();

        $this->assertSame(0, CloudDrive::count());
    }

    // ------------------------------------------------------------------

    private function signedInFrom(string $provider, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? User::factory()->create())->withSession(['cloud.state.'.$provider => 'st'])
            ->get(route('cloud.callback', ['provider' => $provider, 'state' => 'st', 'code' => 'the-code']));
    }

    /** @param  array<string, mixed>  $more */
    private function fakeGoogle(array $more = []): void
    {
        Http::fake($more + [
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.new', 'refresh_token' => '1//lasting', 'expires_in' => 3599, 'scope' => GoogleDrive::SCOPE]),
            'www.googleapis.com/drive/v3/about*' => Http::response(['user' => ['displayName' => 'Ana Cruz', 'emailAddress' => 'ana@example.com']]),
            'www.googleapis.com/drive/v3/files*' => Http::response(['id' => 'folder-123456']),
        ]);
    }

    /** @param  array<string, mixed>  $more */
    private function fakeDropbox(array $more = []): void
    {
        Http::fake($more + [
            'api.dropboxapi.com/oauth2/token' => Http::response(['access_token' => 'sl.new', 'refresh_token' => 'lasting', 'expires_in' => 14400, 'scope' => 'account_info.read files.content.write files.metadata.read']),
            'api.dropboxapi.com/2/users/get_current_account' => Http::response(['name' => ['display_name' => 'Ben Reyes'], 'email' => 'ben@example.com']),
        ]);
    }
}
