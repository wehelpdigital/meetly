<?php

namespace Tests\Feature\Account;

use App\Models\LiveStream;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\StreamLicense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Settings › Live streaming: the licence code of the Windows app, the
 * account's own Facebook app and Google project, the Pages and channels
 * connected through them, and stream keys, on every plan; everything secret
 * is encrypted and never shown again.
 */
class StreamingSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function host(): User
    {
        return User::factory()->onPlan('starter')->create();
    }

    public function test_a_free_account_can_set_it_up_but_one_on_hold_cannot(): void
    {
        $key = ['platform' => 'custom', 'custom_name' => 'Twitch', 'custom_server' => 'rtmp://live.twitch.tv/app', 'custom_key' => 'k'];

        $this->actingAs(User::factory()->create())->get(route('streaming.index'))->assertOk()->assertSee('data-licence', false);
        $this->post(route('streaming.keys.store'), $key)->assertSessionHasNoErrors();
        $this->assertSame(1, StreamDestination::count());

        $this->actingAs(User::factory()->suspended()->create())->post(route('streaming.keys.store'), $key)->assertRedirect(route('streaming.index'))->assertSessionHas('error');
        $this->assertSame(1, StreamDestination::count());
    }

    public function test_shopee_and_lazada_are_coming_soon(): void
    {
        $this->actingAs(User::factory()->create())->get(route('streaming.index'))->assertOk()
            ->assertSee('data-soon="shopee"', false)
            ->assertSee('data-soon="lazada"', false)
            ->assertSee('Coming soon');
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get(route('streaming.index'))->assertRedirect(route('login'));
    }

    public function test_the_page_gives_the_account_one_licence_code_and_keeps_it(): void
    {
        $host = $this->host();

        $this->actingAs($host)->get(route('streaming.index'))->assertOk()
            ->assertSee(route('streaming.callback', 'facebook'))
            ->assertSee(route('streaming.callback', 'youtube'));
        $code = StreamLicense::sole()->code;
        $this->get(route('streaming.index'))->assertSee($code);

        $this->assertMatchesRegularExpression('/^MTLY(-[A-HJKMNP-Z2-9]{5}){4}$/', $code);
        $this->assertStringNotContainsString($code, (string) DB::table('stream_licenses')->value('code'));
    }

    public function test_a_new_code_signs_the_computer_out(): void
    {
        $host = $this->host();
        $license = StreamLicense::factory()->for($host)->ready()->create();
        $old = $license->code;

        $this->actingAs($host)->post(route('streaming.licence.renew'))->assertSessionHas('success');

        $license->refresh();
        $this->assertNotSame($old, $license->code);
        $this->assertFalse($license->isActivated());
        $this->assertNull($license->device_name);
    }

    public function test_disconnecting_the_computer_keeps_the_code(): void
    {
        $host = $this->host();
        $license = StreamLicense::factory()->for($host)->ready()->create();

        $this->actingAs($host)->get(route('streaming.index'))->assertSee('STUDIO-PC');
        $this->delete(route('streaming.computer.destroy'))->assertSessionHas('success');

        $this->assertSame($license->code, $license->fresh()->code);
        $this->assertFalse($license->fresh()->isActivated());
    }

    public function test_a_computer_with_an_older_app_is_told_to_update_it(): void
    {
        $host = $this->host();
        $license = StreamLicense::factory()->for($host)->ready()->create(['app_version' => '1.0.0']);

        $this->actingAs($host)->get(route('streaming.index'))->assertOk()
            ->assertSee('That computer has an older version of the app (1.0.0).');

        $license->update(['app_version' => config('meetly.streaming.app_version')]);
        $this->get(route('streaming.index'))->assertOk()->assertDontSee('older version of the app');
    }

    public function test_saving_a_facebook_app_goes_on_to_facebook_and_keeps_the_secret_encrypted(): void
    {
        $host = $this->host();

        $this->actingAs($host)->put(route('streaming.apps.update', 'facebook'), [
            'facebook_client_id' => '123456789012345', 'facebook_client_secret' => 'top-secret-value',
        ])->assertRedirect(route('streaming.connect', 'facebook'));

        $this->assertSame('top-secret-value', StreamApp::sole()->client_secret);
        $this->assertStringNotContainsString('top-secret-value', (string) DB::table('stream_apps')->value('client_secret'));
        $this->get(route('streaming.index'))->assertDontSee('top-secret-value');

        $target = $this->get(route('streaming.connect', 'facebook'))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('https://www.facebook.com/v27.0/dialog/oauth?', $target);
        $this->assertSame('123456789012345', $query['client_id']);
        $this->assertSame(route('streaming.callback', 'facebook'), $query['redirect_uri']);
        $this->assertSame('pages_show_list,pages_read_engagement,pages_manage_posts,pages_read_user_content,pages_manage_engagement', $query['scope']);
        $this->assertSame(session('streaming.state.facebook'), $query['state']);
        $this->assertStringNotContainsString('top-secret-value', $target);
    }

    public function test_posting_videos_is_asked_for_only_when_the_owner_allows_it(): void
    {
        $host = $this->host();
        StreamApp::factory()->for($host)->create();

        $this->actingAs($host)->get(route('streaming.index'))->assertDontSee('data-connect-videos', false)
            ->assertSeeInOrder(['pages_manage_engagement', 'data-live-feature', 'Live Video API', 'data-video-permission'], false);
        StreamDestination::factory()->for($host)->facebookPage()->create();
        $this->get(route('streaming.index'))->assertSee('data-connect-videos', false);

        $target = $this->get(route('streaming.connect', ['platform' => 'facebook', 'videos' => 1]))->headers->get('Location');
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
        $this->assertSame('pages_show_list,pages_read_engagement,pages_manage_posts,pages_read_user_content,pages_manage_engagement,publish_video', $query['scope']);
    }

    public function test_an_app_with_a_configuration_id_uses_it_instead_of_the_permissions(): void
    {
        $host = $this->host();
        StreamApp::factory()->for($host)->create(['config_id' => '998877665544']);

        $target = $this->actingAs($host)->get(route('streaming.connect', 'facebook'))->headers->get('Location');

        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
        $this->assertSame('998877665544', $query['config_id']);
        $this->assertArrayNotHasKey('scope', $query);
    }

    #[DataProvider('wrongApps')]
    public function test_details_that_cannot_be_right_are_refused(string $platform, array $input, string $field): void
    {
        $this->actingAs($this->host())->put(route('streaming.apps.update', $platform), $input)
            ->assertSessionHasErrorsIn($platform, $field);

        $this->assertSame(0, StreamApp::count());
    }

    public static function wrongApps(): array
    {
        return [
            'a name as the App ID' => ['facebook', ['facebook_client_id' => 'My app', 'facebook_client_secret' => 's'], 'facebook_client_id'],
            'no App secret' => ['facebook', ['facebook_client_id' => '123456789'], 'facebook_client_secret'],
            'a Client ID that is not Google’s' => ['youtube', ['youtube_client_id' => '123456789', 'youtube_client_secret' => 's'], 'youtube_client_id'],
        ];
    }

    public function test_the_secret_may_stay_empty_only_for_the_same_app(): void
    {
        $host = $this->host();
        $app = StreamApp::factory()->for($host)->create(['client_id' => '11111111', 'client_secret' => 'kept']);
        $page = StreamDestination::factory()->for($host)->facebookPage()->create();
        $key = StreamDestination::factory()->for($host)->create(['platform' => 'facebook']);

        $this->actingAs($host)->put(route('streaming.apps.update', 'facebook'), ['facebook_client_id' => '11111111'])->assertSessionHasNoErrors();
        $this->assertSame('kept', $app->fresh()->client_secret);
        $this->assertModelExists($page);

        $this->put(route('streaming.apps.update', 'facebook'), ['facebook_client_id' => '22222222'])->assertSessionHasErrorsIn('facebook', 'facebook_client_secret');
        $this->put(route('streaming.apps.update', 'facebook'), ['facebook_client_id' => '22222222', 'facebook_client_secret' => 'new'])->assertSessionHasNoErrors();

        $this->assertSame('22222222', $app->fresh()->client_id);
        $this->assertModelMissing($page); // connected through the old app
        $this->assertModelExists($key);
    }

    public function test_connecting_facebook_adds_every_page_the_person_can_post_on(): void
    {
        $host = $this->host();
        $app = StreamApp::factory()->for($host)->create(['client_secret' => 'the-app-secret']);
        Http::fake([
            'graph.facebook.com/v27.0/oauth/access_token' => Http::sequence()->push(['access_token' => 'short'])->push(['access_token' => 'long']),
            'graph.facebook.com/v27.0/me/accounts*' => Http::response(['data' => [
                ['id' => '101', 'name' => 'Bakery', 'access_token' => 'page-101', 'tasks' => ['CREATE_CONTENT', 'MANAGE'], 'picture' => ['data' => ['url' => 'https://scontent.example/p.jpg']]],
                ['id' => '102', 'name' => 'Only analytics', 'access_token' => 'page-102', 'tasks' => ['ANALYZE']],
                ['id' => '103', 'name' => 'Choir', 'access_token' => 'page-103', 'tasks' => ['CREATE_CONTENT']],
            ]]),
        ]);

        $this->actingAs($host)->withSession(['streaming.state.facebook' => 'abc'])
            ->get(route('streaming.callback', ['platform' => 'facebook', 'code' => 'the-code', 'state' => 'abc']))
            ->assertRedirect(route('streaming.index').'#facebook')->assertSessionHas('success', 'Connected: Bakery, Choir.');

        $this->assertSame(['101' => 'page-101', '103' => 'page-103'], StreamDestination::orderBy('external_id')->get()->pluck('access_token', 'external_id')->all());
        $this->assertStringNotContainsString('page-101', (string) DB::table('stream_destinations')->value('access_token'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['client_secret'] === 'the-app-secret' && ($r['code'] ?? null) === 'the-code' && $r['redirect_uri'] === route('streaming.callback', 'facebook'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && ($r['grant_type'] ?? null) === 'fb_exchange_token' && $r['fb_exchange_token'] === 'short');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'me/accounts') && $r->hasHeader('Authorization', 'Bearer long') && str_contains($r->url(), hash_hmac('sha256', 'long', 'the-app-secret')));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), $app->client_secret));
    }

    public function test_connecting_again_updates_the_page_instead_of_adding_it_twice(): void
    {
        $host = $this->host();
        StreamApp::factory()->for($host)->create();
        $page = StreamDestination::factory()->for($host)->facebookPage()->create(['external_id' => '101', 'last_error' => 'Signed out']);
        Http::fake([
            '*/oauth/access_token' => Http::response(['access_token' => 't']),
            '*/me/accounts*' => Http::response(['data' => [['id' => '101', 'name' => 'New name', 'access_token' => 'fresh', 'tasks' => ['CREATE_CONTENT']]]]),
        ]);

        $this->actingAs($host)->withSession(['streaming.state.facebook' => 's'])->get(route('streaming.callback', ['platform' => 'facebook', 'code' => 'c', 'state' => 's']));

        $this->assertSame(1, StreamDestination::count());
        $this->assertSame(['New name', 'fresh', null], [$page->fresh()->name, $page->fresh()->access_token, $page->fresh()->last_error]);
    }

    public function test_youtube_lets_the_owner_pick_another_of_their_channels(): void
    {
        $host = $this->host();
        StreamApp::factory()->for($host)->youtube()->create();

        $this->actingAs($host)->get(route('streaming.index'))->assertDontSee('data-other-channel', false);
        StreamDestination::factory()->for($host)->youtubeChannel()->create();
        $this->get(route('streaming.index'))->assertSee('data-other-channel', false)->assertSee('Connect another channel');

        $target = $this->get(route('streaming.connect', 'youtube'))->headers->get('Location');
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
        $this->assertStringContainsString('select_account', $query['prompt'], 'Google asks which account and channel each time.');
    }

    public function test_connecting_youtube_keeps_the_channel_with_its_lasting_access(): void
    {
        $host = $this->host();
        StreamApp::factory()->for($host)->youtube()->create();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3599]),
            'www.googleapis.com/youtube/v3/channels*' => Http::response(['items' => [['id' => 'UC1', 'snippet' => ['title' => 'My channel', 'thumbnails' => ['default' => ['url' => 'https://yt3.example/a.jpg']]]]]]),
        ]);

        $this->actingAs($host)->withSession(['streaming.state.youtube' => 's'])
            ->get(route('streaming.callback', ['platform' => 'youtube', 'code' => 'c', 'state' => 's']))
            ->assertSessionHas('success', 'Connected: My channel.');

        $channel = StreamDestination::sole();
        $this->assertSame(['UC1', 'a', 'r'], [$channel->external_id, $channel->access_token, $channel->refresh_token]);
        $this->assertTrue($channel->token_expires_at->between(now()->addMinutes(58), now()->addMinutes(61)));
    }

    public function test_a_sign_in_that_was_not_started_here_connects_nothing(): void
    {
        $host = $this->host();
        StreamApp::factory()->for($host)->create();

        $this->actingAs($host)->withSession(['streaming.state.facebook' => 'mine'])
            ->get(route('streaming.callback', ['platform' => 'facebook', 'code' => 'c', 'state' => 'theirs']))->assertSessionHas('error');
        // the state is used up: the right one no longer works either
        $this->get(route('streaming.callback', ['platform' => 'facebook', 'code' => 'c', 'state' => 'mine']))->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertSame(0, StreamDestination::count());
    }

    public function test_saying_no_to_the_platform_explains_itself(): void
    {
        $host = $this->host();
        StreamApp::factory()->for($host)->create();

        $this->actingAs($host)->withSession(['streaming.state.facebook' => 's'])
            ->get(route('streaming.callback', ['platform' => 'facebook', 'error' => 'access_denied', 'state' => 's']))
            ->assertSessionHas('error', 'Facebook was not connected: it needs your permission to go live for you.');
    }

    public function test_a_problem_at_google_says_what_to_do(): void
    {
        $host = $this->host();
        StreamApp::factory()->for($host)->youtube()->create();
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_client'], 401)]);

        $this->actingAs($host)->withSession(['streaming.state.youtube' => 's'])
            ->get(route('streaming.callback', ['platform' => 'youtube', 'code' => 'c', 'state' => 's']))
            ->assertSessionHas('error', 'Google does not know this Client ID and secret. Copy both again from your Google project.');
    }

    public function test_a_stream_key_is_saved_encrypted_and_changed_without_typing_it_again(): void
    {
        $host = $this->host();

        $this->actingAs($host)->post(route('streaming.keys.store'), ['platform' => 'custom', 'custom_name' => 'Twitch', 'custom_server' => ' rtmp://live.twitch.tv/app ', 'custom_key' => 'live_123'])
            ->assertRedirect(route('streaming.index').'#custom')->assertSessionHasNoErrors();
        $key = StreamDestination::sole();
        $this->assertSame(['rtmp://live.twitch.tv/app', 'live_123'], [$key->server_url, $key->stream_key]);
        $this->assertStringNotContainsString('live_123', (string) DB::table('stream_destinations')->value('stream_key'));
        $this->get(route('streaming.index'))->assertSee('Twitch')->assertDontSee('live_123');

        $this->post(route('streaming.keys.store'), ['platform' => 'custom', 'destination_id' => $key->id, 'custom_name' => 'Twitch 2', 'custom_server' => 'rtmp://live.twitch.tv/app', 'custom_key' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['Twitch 2', 'live_123'], [$key->fresh()->name, $key->fresh()->stream_key]);
    }

    #[DataProvider('wrongServers')]
    public function test_only_streaming_addresses_are_taken(string $server): void
    {
        $this->actingAs($this->host())->post(route('streaming.keys.store'), ['platform' => 'custom', 'custom_name' => 'X', 'custom_server' => $server, 'custom_key' => 'k'])
            ->assertSessionHasErrorsIn('custom_key', 'custom_server');

        $this->assertSame(0, StreamDestination::count());
    }

    public static function wrongServers(): array
    {
        return [
            'a web page' => ['https://www.facebook.com/live/producer'],
            'no host' => ['rtmp://'],
            'a script' => ['javascript:alert(1)'],
            'spaces in it' => ['rtmp://live.example.com/app key'],
        ];
    }

    public function test_tiktok_needs_no_key_up_front(): void
    {
        $this->actingAs($this->host())->post(route('streaming.keys.store'), ['platform' => 'tiktok', 'tiktok_name' => 'TikTok'])->assertSessionHasNoErrors();

        $this->assertSame(['tiktok', null], [StreamDestination::sole()->platform, StreamDestination::sole()->stream_key]);
    }

    public function test_nobody_changes_or_removes_another_accounts_places(): void
    {
        $theirs = StreamDestination::factory()->create(['name' => 'Theirs']);

        $this->actingAs($this->host())->delete(route('streaming.destinations.destroy', $theirs->id))->assertNotFound();
        $this->post(route('streaming.keys.store'), ['platform' => 'custom', 'destination_id' => $theirs->id, 'custom_name' => 'Mine', 'custom_server' => 'rtmp://a.example/app', 'custom_key' => 'k'])->assertNotFound();

        $this->assertSame('Theirs', $theirs->fresh()->name);
    }

    public function test_disconnecting_a_platform_forgets_its_app_and_accounts_but_not_stream_keys(): void
    {
        $host = $this->host();
        StreamApp::factory()->for($host)->create();
        $page = StreamDestination::factory()->for($host)->facebookPage()->create();
        $key = StreamDestination::factory()->for($host)->create(['platform' => 'facebook']);

        $this->actingAs($host)->delete(route('streaming.apps.destroy', 'facebook'))->assertSessionHas('success');

        $this->assertSame(0, StreamApp::count());
        $this->assertModelMissing($page);
        $this->assertModelExists($key);
    }

    public function test_deleting_the_account_deletes_everything_kept_for_streaming(): void
    {
        $host = $this->host();
        $other = StreamDestination::factory()->create();
        StreamLicense::factory()->for($host)->create();
        StreamApp::factory()->for($host)->create();
        LiveStream::factory()->for($host)->to(StreamDestination::factory()->for($host)->create())->create();

        $this->actingAs($host)->delete(route('settings.destroy'), ['password' => 'password', 'confirm' => 'DELETE'])->assertRedirect();

        foreach ([StreamLicense::class, StreamApp::class, StreamDestination::class, LiveStream::class] as $model) {
            $this->assertSame(0, $model::where('user_id', $host->id)->count(), $model);
        }
        $this->assertModelExists($other);
    }

    public function test_the_page_offers_the_app_that_was_built(): void
    {
        $source = (string) file_get_contents(resource_path('streamer/App.cs'));
        $this->assertStringContainsString('public const string Version = "'.config('meetly.streaming.app_version').'";', $source);
        $this->assertFileExists(public_path(config('meetly.streaming.app_file')));
    }

    public function test_the_antivirus_help_shows_the_fingerprint_of_the_file_offered(): void
    {
        // a public folder of the test's own, so the real app (which an antivirus may hold) is never read
        $public = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lj-public-'.uniqid();
        $this->app->usePublicPath($public);
        $this->withoutVite();
        $host = $this->host();

        $this->actingAs($host)->get(route('streaming.index'))->assertOk()
            ->assertSee('id="antivirus"', false)
            ->assertSee('Please don’t turn your antivirus off')
            ->assertSee('Manage exclusions')
            ->assertDontSee('data-sha256', false);

        $file = $public.DIRECTORY_SEPARATOR.config('meetly.streaming.app_file');
        mkdir(dirname($file), 0777, true);
        file_put_contents($file, 'a stand-in for LemonJuice Streamer');

        try {
            $this->get(route('streaming.index'))->assertOk()
                ->assertSee('data-sha256>'.strtoupper(hash('sha256', 'a stand-in for LemonJuice Streamer')).'</code>', false)
                ->assertSee('Get-FileHash');
        } finally {
            unlink($file);
        }
    }

    public function test_the_old_download_address_sends_people_to_the_app(): void
    {
        $this->get('/downloads/MeetlyStreamer.exe')
            ->assertStatus(301)
            ->assertRedirect(url(config('meetly.streaming.app_file')));
    }
}
