<?php

namespace Tests\Feature\Meet;

use App\Http\Controllers\Meet\MeetLiveController;
use App\Models\LiveStream;
use App\Models\MeetRoom;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\StreamLicense;
use App\Models\User;
use App\Services\Streaming\LiveStreams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Going live from the meeting room (/meet/live): the live video is made on
 * each chosen Page or channel, the page gets a ticket for the Windows app but
 * never a key, one platform's problem does not stop the others, and everything
 * is ended on the platforms when it is over, also when the app goes quiet.
 */
class MeetLiveTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $host;

    private MeetRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->host = User::factory()->onPlan('starter')->create();
        $this->room = $this->meetRoom($this->host);
    }

    private function appReady(): void
    {
        StreamLicense::factory()->for($this->host)->ready('', 47813)->create();
    }

    /** @param  list<StreamDestination>  $to */
    private function goLive(array $to, array $extra = [])
    {
        return $this->actingAs($this->host)->postJson(route('meet.live.begin'), $extra + [
            'code' => $this->room->code, 'title' => 'Sunday service', 'destinations' => array_map(fn ($d) => $d->id, $to),
        ]);
    }

    private function fakeFacebook(): void
    {
        Http::fake([
            'graph.facebook.com/v27.0/555/live_videos' => Http::response(['id' => '9001', 'secure_stream_url' => 'rtmps://live-api-s.facebook.com:443/rtmp/FB-9001-0-Abc?s_bl=1&s_oil=2&a=x/y']),
            'graph.facebook.com/v27.0/9001*' => Http::response(['permalink_url' => '/page/videos/9001/', 'id' => '9001']),
        ]);
    }

    private function fakeYouTube(string $status = 'live'): void
    {
        Http::fake([
            'www.googleapis.com/youtube/v3/liveBroadcasts/bind*' => Http::response(['id' => 'bc1']),
            'www.googleapis.com/youtube/v3/liveBroadcasts/transition*' => Http::response(['id' => 'bc1']),
            'www.googleapis.com/youtube/v3/liveBroadcasts*' => fn (Request $r) => match ($r->method()) {
                'POST' => Http::response(['id' => 'bc1']),
                'GET' => Http::response(['items' => [['id' => 'bc1', 'status' => ['lifeCycleStatus' => $status]]]]),
                default => Http::response('', 204),
            },
            'www.googleapis.com/youtube/v3/liveStreams*' => Http::response(['id' => 'st1', 'cdn' => ['ingestionInfo' => [
                'streamName' => 'abcd-efgh', 'ingestionAddress' => 'rtmp://a.rtmp.youtube.com/live2', 'rtmpsIngestionAddress' => 'rtmps://a.rtmps.youtube.com/live2',
            ]]]),
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'renewed', 'expires_in' => 3600]),
        ]);
    }

    public function test_setup_lists_the_accounts_places_without_any_secret(): void
    {
        $this->appReady();
        StreamDestination::factory()->for($this->host)->facebookPage()->create(['name' => 'Bakery', 'access_token' => 'SECRET-1']);
        StreamDestination::factory()->for($this->host)->create(['name' => 'Twitch', 'stream_key' => 'SECRET-2']);
        StreamDestination::factory()->create(['name' => 'Someone else’s']);

        $answer = $this->actingAs($this->host)->getJson(route('meet.live.setup'))->assertOk()
            ->assertJsonPath('data.app', ['connected' => true, 'ready' => true, 'port' => 47813, 'device' => 'STUDIO-PC'])
            ->assertJsonPath('data.destinations.*.name', ['Twitch', 'Bakery']);

        $this->assertStringNotContainsString('SECRET', $answer->getContent());
    }

    public function test_going_live_on_a_stream_key_gives_the_page_a_ticket_but_no_key(): void
    {
        $this->appReady();
        $twitch = StreamDestination::factory()->for($this->host)->create(['stream_key' => 'SECRET-KEY']);

        $answer = $this->goLive([$twitch])->assertOk()->assertJsonPath('data.port', 47813)->assertJsonPath('data.stream.targets.0.status', 'connecting');

        $stream = LiveStream::sole();
        $this->assertStringNotContainsString('SECRET-KEY', $answer->getContent());
        $this->assertSame(hash('sha256', $answer->json('data.ticket')), $stream->ticket_hash);
        $this->assertSame('SECRET-KEY', $stream->targets[0]['key']);
        $this->assertSame('starting', $stream->status);
    }

    public function test_a_facebook_page_gets_a_live_video_made_for_it(): void
    {
        $this->appReady();
        StreamApp::factory()->for($this->host)->create(['client_secret' => 'app-secret']);
        $page = StreamDestination::factory()->for($this->host)->facebookPage()->create(['external_id' => '555', 'access_token' => 'page-token']);
        $this->fakeFacebook();

        $this->goLive([$page], ['description' => 'Join us'])->assertOk()->assertJsonPath('data.stream.targets.0.watchUrl', 'https://www.facebook.com/page/videos/9001/');

        $target = LiveStream::sole()->targets[0];
        $this->assertSame(['rtmps://live-api-s.facebook.com:443/rtmp/', 'FB-9001-0-Abc?s_bl=1&s_oil=2&a=x/y', '9001'], [$target['server'], $target['key'], $target['broadcastId']]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/555/live_videos') && $r['status'] === 'LIVE_NOW' && $r['title'] === 'Sunday service' && $r['description'] === 'Join us'
            && $r->hasHeader('Authorization', 'Bearer page-token') && $r['appsecret_proof'] === hash_hmac('sha256', 'page-token', 'app-secret'));
    }

    public function test_a_youtube_channel_gets_a_broadcast_bound_to_a_stream(): void
    {
        $this->appReady();
        StreamApp::factory()->for($this->host)->youtube()->create();
        $channel = StreamDestination::factory()->for($this->host)->youtubeChannel()->create(['access_token' => 'old', 'token_expires_at' => now()->subMinute()]);
        $this->fakeYouTube();

        $this->goLive([$channel], ['privacy' => 'unlisted'])->assertOk()->assertJsonPath('data.stream.targets.0.watchUrl', 'https://www.youtube.com/watch?v=bc1');

        $target = LiveStream::sole()->targets[0];
        $this->assertSame(['rtmps://a.rtmps.youtube.com/live2', 'abcd-efgh', 'bc1'], [$target['server'], $target['key'], $target['broadcastId']]);
        $this->assertSame('renewed', $channel->fresh()->access_token);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), 'liveBroadcasts?') && $r['status']['privacyStatus'] === 'unlisted'
            && $r['status']['selfDeclaredMadeForKids'] === false && $r['contentDetails']['enableAutoStart'] === true && $r->hasHeader('Authorization', 'Bearer renewed'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'liveBroadcasts/bind') && str_contains($r->url(), 'id=bc1') && str_contains($r->url(), 'streamId=st1'));
    }

    public function test_a_channel_that_may_not_embed_live_video_still_goes_live(): void
    {
        $this->appReady();
        StreamApp::factory()->for($this->host)->youtube()->create();
        $channel = StreamDestination::factory()->for($this->host)->youtubeChannel()->create();
        Http::fake(['*/youtube/v3/liveBroadcasts?*' => Http::sequence()
            ->push(['error' => ['message' => 'No', 'errors' => [['reason' => 'invalidEmbedSetting']]]], 400)
            ->push(['id' => 'bc1'])]);
        $this->fakeYouTube();

        $this->goLive([$channel])->assertOk()->assertJsonPath('data.stream.targets.0.status', 'connecting');

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && ($r['contentDetails']['enableEmbed'] ?? null) === false);
    }

    public function test_one_platforms_problem_does_not_stop_the_others(): void
    {
        $this->appReady();
        StreamApp::factory()->for($this->host)->create();
        $page = StreamDestination::factory()->for($this->host)->facebookPage()->create(['external_id' => '555']);
        $twitch = StreamDestination::factory()->for($this->host)->create();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 100, 'message' => 'x', 'error_user_msg' => 'Your Page needs 100 followers.']], 400)]);

        $this->goLive([$page, $twitch])->assertOk()
            ->assertJsonPath('data.stream.targets.0.status', 'failed')
            ->assertJsonPath('data.stream.targets.0.error', 'Facebook said: Your Page needs 100 followers.')
            ->assertJsonPath('data.stream.targets.1.status', 'connecting');
        $this->assertNotNull(LiveStream::sole()->ticket_hash);
        $this->assertSame('Facebook said: Your Page needs 100 followers.', $page->fresh()->last_error);
    }

    public function test_there_is_no_ticket_when_every_platform_failed(): void
    {
        $this->appReady();
        $page = StreamDestination::factory()->for($this->host)->facebookPage()->create(); // its Facebook app was removed

        $this->goLive([$page])->assertOk()->assertJsonPath('data.ticket', null);

        $this->assertSame('failed', LiveStream::sole()->status);
    }

    public function test_a_broadcast_youtube_could_not_finish_making_is_removed(): void
    {
        $this->appReady();
        StreamApp::factory()->for($this->host)->youtube()->create();
        $channel = StreamDestination::factory()->for($this->host)->youtubeChannel()->create();
        Http::fake([
            '*/liveBroadcasts?*' => fn (Request $r) => $r->method() === 'POST' ? Http::response(['id' => 'bc1']) : Http::response('', 204),
            '*/liveStreams?*' => Http::response(['error' => ['message' => 'No', 'errors' => [['reason' => 'liveStreamingNotEnabled']]]], 403),
        ]);

        $error = $this->goLive([$channel])->assertOk()->json('data.stream.targets.0.error');

        $this->assertStringContainsString('youtube.com/features', $error);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), 'id=bc1'));
    }

    public function test_tiktoks_key_is_typed_for_each_live_video(): void
    {
        $this->appReady();
        $tiktok = StreamDestination::factory()->for($this->host)->tiktok()->create();

        $this->goLive([$tiktok])->assertOk()->assertJsonPath('data.stream.targets.0.status', 'failed');
        $this->goLive([$tiktok], ['keys' => [$tiktok->id => ['server' => 'https://tiktok.com', 'key' => 'k']]])->assertUnprocessable();
        $this->goLive([$tiktok], ['keys' => [$tiktok->id => ['server' => 'rtmp://push.tiktok.example/stage', 'key' => 'today']]])
            ->assertOk()->assertJsonPath('data.stream.targets.0.status', 'connecting');

        $target = LiveStream::latest('id')->first()->targets[0];
        $this->assertSame(['rtmp://push.tiktok.example/stage', 'today'], [$target['server'], $target['key']]);
    }

    public function test_it_needs_the_app_started_ones_own_room_and_places_and_an_account_not_on_hold(): void
    {
        $mine = StreamDestination::factory()->for($this->host)->create();
        $theirs = StreamDestination::factory()->create();

        $this->goLive([$mine])->assertConflict(); // the app is not started
        $this->appReady();
        $this->goLive([$theirs])->assertConflict();
        $this->goLive([$mine], ['code' => $this->meetRoom(User::factory()->create())->code])->assertNotFound();
        $this->goLive([$mine], ['title' => ''])->assertUnprocessable();
        $this->host->forceFill(['status' => 'suspended'])->save();
        $this->goLive([$mine])->assertForbidden();

        $this->assertSame(0, LiveStream::count());
    }

    public function test_going_live_is_for_paid_plans(): void
    {
        $this->appReady();
        $mine = StreamDestination::factory()->for($this->host)->create();
        $this->host->forceFill(['plan' => 'free', 'plan_ends_at' => null])->save();

        $this->actingAs($this->host)->getJson(route('meet.live.setup'))->assertOk()->assertJsonPath('data.paid', false);
        $this->goLive([$mine])->assertStatus(402)->assertJsonPath('message', MeetLiveController::PAID_ONLY);
        $this->assertSame(0, LiveStream::count());
    }

    public function test_guests_cannot_go_live(): void
    {
        $this->getJson(route('meet.live.setup'))->assertUnauthorized();
        $this->postJson(route('meet.live.begin'), [])->assertUnauthorized();
    }

    public function test_a_live_video_in_another_meeting_is_not_cut_off_but_a_forgotten_one_is(): void
    {
        $this->appReady();
        $twitch = StreamDestination::factory()->for($this->host)->create();
        $other = LiveStream::factory()->for($this->host)->to($twitch)->create(['room_id' => $this->room->id + 1, 'title' => 'Other show']);

        $this->goLive([$twitch])->assertConflict();
        $this->assertSame('live', $other->fresh()->status);

        $this->travel(3)->minutes(); // its app has not reported since
        $this->goLive([$twitch])->assertOk();
        $this->assertSame('ended', $other->fresh()->status);
    }

    public function test_stopping_ends_it_on_the_platforms_once(): void
    {
        StreamApp::factory()->for($this->host)->create();
        StreamApp::factory()->for($this->host)->youtube()->create();
        $page = StreamDestination::factory()->for($this->host)->facebookPage()->create();
        $channel = StreamDestination::factory()->for($this->host)->youtubeChannel()->create();
        $stream = LiveStream::factory()->for($this->host)->to($page, $channel)->create(['room_id' => $this->room->id]);
        Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'video-'.$page->id])]);
        $this->fakeYouTube();

        $this->actingAs($this->host)->postJson(route('meet.live.stop', $stream->id))->assertOk()->assertJsonPath('data.status', 'ended');
        $this->postJson(route('meet.live.stop', $stream->id))->assertOk();

        $ended = Http::recorded(fn (Request $r) => str_contains($r->url(), '/video-'.$page->id) && ($r['end_live_video'] ?? null) === 'true');
        $completed = Http::recorded(fn (Request $r) => str_contains($r->url(), 'liveBroadcasts/transition') && str_contains($r->url(), 'broadcastStatus=complete'));
        $this->assertCount(1, $ended);
        $this->assertCount(1, $completed);
    }

    public function test_a_youtube_broadcast_that_never_got_video_is_removed(): void
    {
        StreamApp::factory()->for($this->host)->youtube()->create();
        $channel = StreamDestination::factory()->for($this->host)->youtubeChannel()->create();
        $stream = LiveStream::factory()->for($this->host)->to($channel)->create(['status' => 'starting']);
        $this->fakeYouTube('ready');

        app(LiveStreams::class)->finish($stream);

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), 'liveBroadcasts?id=video-'.$channel->id));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'transition'));
    }

    public function test_a_platform_that_cannot_be_reached_does_not_keep_the_live_video_open(): void
    {
        StreamApp::factory()->for($this->host)->create();
        $stream = LiveStream::factory()->for($this->host)->to(StreamDestination::factory()->for($this->host)->facebookPage()->create())->create();
        Http::fake(['graph.facebook.com/*' => Http::failedConnection()]);

        $this->actingAs($this->host)->postJson(route('meet.live.stop', $stream->id))->assertOk();

        $this->assertSame('ended', $stream->fresh()->status);
    }

    public function test_nobody_sees_or_stops_another_accounts_live_video(): void
    {
        $theirs = LiveStream::factory()->create();

        $this->actingAs($this->host)->getJson(route('meet.live.show', $theirs->id))->assertNotFound();
        $this->postJson(route('meet.live.stop', $theirs->id))->assertNotFound();
        $this->assertSame('live', $theirs->fresh()->status);
    }

    public function test_housekeeping_ends_a_live_video_its_app_went_quiet_on(): void
    {
        $twitch = StreamDestination::factory()->for($this->host)->create();
        $quiet = LiveStream::factory()->for($this->host)->to($twitch)->create(['seen_at' => now()->subMinutes(6)]);
        $running = LiveStream::factory()->to($twitch)->create(['seen_at' => now()->subMinutes(2)]);

        $this->artisan('meet:prune')->assertSuccessful();

        $this->assertSame('ended', $quiet->fresh()->status);
        $this->assertSame('live', $running->fresh()->status);
    }

    public function test_everyone_in_the_room_is_told_it_is_live_and_where(): void
    {
        $guest = $this->joinAsGuest($this->room, 'Ben');
        $poll = fn () => $this->poll($guest)->assertOk();
        $poll()->assertJsonPath('data.live', null);

        $page = StreamDestination::factory()->for($this->host)->facebookPage()->create();
        $own = StreamDestination::factory()->for($this->host)->create(['name' => 'Parish site']);
        $stream = LiveStream::factory()->for($this->host)->to($page, $own)->create(['room_id' => $this->room->id]);

        $poll()->assertJsonPath('data.live.on', ['Facebook', 'Parish site'])->assertJsonPath('data.live.since', $stream->started_at->getTimestampMs());
    }
}
