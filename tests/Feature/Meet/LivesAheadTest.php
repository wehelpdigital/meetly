<?php

namespace Tests\Feature\Meet;

use App\Models\LiveStream;
use App\Models\MeetRoom;
use App\Models\SocialPost;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\StreamLicense;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A meeting's or webinar's live video made ahead on Facebook and YouTube
 * (LivesAhead, paid plans): made when the dated meeting is saved, moved with
 * its time, removed when unticked or deleted, made a week ahead on Facebook,
 * and used when the host goes live.
 */
class LivesAheadTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $host;

    private StreamDestination $page;

    private StreamDestination $channel;

    /** What YouTube says of the broadcast made ahead (lifeCycleStatus). */
    private string $broadcast = 'ready';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        MeetRooms::flush();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 09:00', 'Asia/Manila'));
        $this->host = User::factory()->onPlan('starter')->create();
        StreamApp::factory()->for($this->host)->create(['client_secret' => 'app-secret']);
        StreamApp::factory()->for($this->host)->youtube()->create();
        $this->page = StreamDestination::factory()->for($this->host)->facebookPage()->create(['name' => 'Lia Bakes', 'external_id' => '555', 'access_token' => 'page-token']);
        $this->channel = StreamDestination::factory()->for($this->host)->youtubeChannel()->create(['name' => 'Lia Bakes TV']);
    }

    public function test_saving_a_dated_meeting_makes_its_lives_on_facebook_and_youtube(): void
    {
        $this->fakePlatforms();

        $this->actingAs($this->host)->post(route('meetings.store'), $this->form(['lives' => [$this->page->id, $this->channel->id], 'livePrivacy' => 'unlisted']))
            ->assertRedirect(route('meetings.show', MeetRoom::query()->latest('id')->value('id')).'#form')->assertSessionMissing('error');

        $starts = CarbonImmutable::parse('2026-12-26 19:00', 'Asia/Manila');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/555/live_videos') && $r['status'] === 'SCHEDULED_UNPUBLISHED'
            && (int) $r['event_params'] === $starts->getTimestamp() && $r['title'] === 'Christmas baking class' && $r->hasHeader('Authorization', 'Bearer page-token'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), 'liveBroadcasts?')
            && $r['snippet']['scheduledStartTime'] === '2026-12-26T11:00:00Z' && $r['status']['privacyStatus'] === 'unlisted' && $r['contentDetails']['enableAutoStart'] === true);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'liveStreams') || str_contains($r->url(), 'bind'));

        $room = MeetRoom::sole();
        $this->assertSame([
            ['facebook', '9100', 'https://www.facebook.com/liabakes/videos/9100/', 'scheduled', null],
            ['youtube', 'bc1', 'https://www.youtube.com/watch?v=bc1', 'scheduled', 'unlisted'],
        ], SocialPost::where('room_id', $room->id)->orderBy('platform')->get()->map(fn ($p) => [$p->platform, $p->external_id, $p->url, $p->status, $p->privacy])->all());
        $this->assertTrue(SocialPost::where('platform', 'youtube')->sole()->publish_at->equalTo($starts));

        $this->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee('Its live videos, scheduled ahead')->assertSee('https://www.youtube.com/watch?v=bc1')->assertSee('https://www.facebook.com/liabakes/videos/9100/');
        $this->assertSame(['Scheduled live', 'Scheduled live'], array_column($this->get(route('posts.index'))->viewData('posts'), 'statusLabel'));
        $this->assertSame([$this->page->id, $this->channel->id], $this->get(route('meetings.index'))->viewData('upcoming')[0]['form']['lives'] ?? null);
    }

    public function test_a_webinar_gets_its_live_made_ahead_too(): void
    {
        $this->fakePlatforms();

        $this->actingAs($this->host)->get(route('webinars.index'))->assertOk()
            ->assertSee('Schedule its live video on Facebook or YouTube')->assertSee('Lia Bakes TV');
        $this->post(route('webinars.store'), $this->form(['maxPeople' => 200, 'lives' => [$this->channel->id]]))->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame(['webinar', 'youtube', 'scheduled'], [MeetRoom::sole()->mode, SocialPost::sole()->platform, SocialPost::sole()->status]);
    }

    public function test_a_free_account_is_offered_the_plans_and_nothing_is_made(): void
    {
        $free = User::factory()->create();
        StreamApp::factory()->for($free)->youtube()->create();
        $channel = StreamDestination::factory()->for($free)->youtubeChannel()->create();

        $this->actingAs($free)->get(route('meetings.index'))->assertOk()->assertSee('Going live and scheduling lives is on the Starter plan.');
        $this->post(route('meetings.store'), $this->form(['lives' => [$channel->id]]))->assertRedirect(route('meetings.show', MeetRoom::query()->latest('id')->value('id')).'#form');

        Http::assertNothingSent();
        $this->assertSame(0, SocialPost::count());
        $this->assertSame(1, MeetRoom::count());
    }

    public function test_a_new_time_or_name_moves_them_and_saving_unchanged_sends_nothing(): void
    {
        $this->fakePlatforms();
        $room = $this->madeAhead();

        $this->put(route('meetings.update', $room->id), $this->form(['time' => '20:30', 'lives' => [$this->page->id, $this->channel->id]]))->assertSessionMissing('error');

        $moved = CarbonImmutable::parse('2026-12-26 20:30', 'Asia/Manila');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with(explode('?', $r->url())[0], '/v27.0/9100') && (int) $r['event_params'] === $moved->getTimestamp());
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), 'liveBroadcasts?part=snippet') && $r['id'] === 'bc1' && $r['snippet']['scheduledStartTime'] === '2026-12-26T12:30:00Z');
        $this->assertSame(2, SocialPost::where('status', 'scheduled')->count());
        $this->assertTrue(SocialPost::where('platform', 'facebook')->sole()->publish_at->equalTo($moved));

        $this->forgetRequests();
        $this->put(route('meetings.update', $room->id), $this->form(['time' => '20:30', 'lives' => [$this->page->id, $this->channel->id]]));
        $this->put(route('meetings.update', $room->id), ['title' => 'Christmas baking class', 'date' => '2026-12-26', 'time' => '20:30']);
        Http::assertNothingSent();
        $this->assertSame(2, SocialPost::where('status', 'scheduled')->count());
    }

    public function test_unticking_one_removes_it_and_deleting_the_meeting_removes_the_rest(): void
    {
        $this->fakePlatforms();
        $room = $this->madeAhead();

        $this->put(route('meetings.update', $room->id), $this->form(['lives' => [$this->channel->id]]));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_starts_with($r->url(), 'https://graph.facebook.com/v27.0/9100?'));
        $this->assertSame(['cancelled', 'scheduled'], SocialPost::orderBy('platform')->pluck('status')->all());

        $this->delete(route('meetings.destroy', $room->id))->assertRedirect(route('meetings.index'));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), 'liveBroadcasts?id=bc1'));
        $this->assertSame(['cancelled', 'cancelled'], SocialPost::orderBy('platform')->pluck('status')->all());
    }

    public function test_a_meeting_that_loses_its_date_loses_its_lives(): void
    {
        $this->fakePlatforms();
        $room = $this->madeAhead();

        $this->put(route('meetings.update', $room->id), ['title' => 'Christmas baking class', 'livesForm' => '1', 'lives' => [$this->channel->id]]);

        $this->assertSame(['cancelled', 'cancelled'], SocialPost::orderBy('platform')->pluck('status')->all());
    }

    public function test_facebook_makes_a_live_only_a_week_ahead_so_it_waits_until_then(): void
    {
        $this->fakePlatforms();

        $this->actingAs($this->host)->post(route('meetings.store'), $this->form(['date' => '2027-01-15', 'lives' => [$this->page->id]]));

        Http::assertNothingSent();
        $post = SocialPost::sole();
        $this->assertSame(['waiting', null], [$post->status, $post->external_id]);
        $this->artisan('meet:lives-ahead')->assertSuccessful();
        Http::assertNothingSent();

        $this->travelTo(CarbonImmutable::parse('2027-01-09 08:00', 'Asia/Manila'));
        $this->artisan('meet:lives-ahead')->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/555/live_videos') && (int) $r['event_params'] === CarbonImmutable::parse('2027-01-15 19:00', 'Asia/Manila')->getTimestamp());
        $this->assertSame(['scheduled', '9100'], [$post->fresh()->status, $post->fresh()->external_id]);
    }

    public function test_a_platforms_problem_is_said_but_the_meeting_is_saved(): void
    {
        Http::fake([
            'graph.facebook.com/v27.0/555/live_videos' => Http::response(['error' => ['code' => 200, 'message' => '(#200) Permissions error']], 403),
            'www.googleapis.com/youtube/v3/liveBroadcasts*' => Http::response(['id' => 'bc1']),
        ]);

        $this->actingAs($this->host)->post(route('meetings.store'), $this->form(['lives' => [$this->page->id, $this->channel->id]]))
            ->assertRedirect(route('meetings.show', MeetRoom::query()->latest('id')->value('id')).'#form')->assertSessionHas('error', fn (string $said) => str_starts_with($said, 'The live video on Facebook (“Lia Bakes”) was not made ahead:'));

        $this->assertSame(1, MeetRoom::count());
        $this->assertSame(['failed', 'scheduled'], SocialPost::orderBy('platform')->pluck('status')->all());
    }

    public function test_a_form_without_the_lives_part_leaves_them_alone(): void
    {
        $this->fakePlatforms();
        $room = $this->madeAhead();

        $this->put(route('meetings.update', $room->id), ['title' => 'Christmas baking class', 'date' => '2026-12-26', 'time' => '19:00']);

        $this->assertSame(['scheduled', 'scheduled'], SocialPost::pluck('status')->all());
    }

    public function test_going_live_uses_the_lives_made_ahead(): void
    {
        $this->fakePlatforms();
        $room = $this->madeAhead();
        StreamLicense::factory()->for($this->host)->ready('', 47813)->create();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 18:55', 'Asia/Manila'));

        $this->getJson(route('meet.live.setup', ['code' => $room->code]))->assertOk()
            ->assertJsonPath('data.destinations.*.ahead', ['https://www.facebook.com/liabakes/videos/9100/', 'https://www.youtube.com/watch?v=bc1']);
        $this->forgetRequests();

        $this->postJson(route('meet.live.begin'), ['code' => $room->code, 'title' => 'Christmas baking class', 'destinations' => [$this->page->id, $this->channel->id]])
            ->assertOk()
            ->assertJsonPath('data.stream.targets.0.watchUrl', 'https://www.facebook.com/liabakes/videos/9100/')
            ->assertJsonPath('data.stream.targets.1.watchUrl', 'https://www.youtube.com/watch?v=bc1');

        $targets = LiveStream::sole()->targets;
        $this->assertSame(['rtmps://live-api-s.facebook.com:443/rtmp/', 'FB-9100-0-Abc?s_bl=1', '9100'], [$targets[0]['server'], $targets[0]['key'], $targets[0]['broadcastId']]);
        $this->assertSame(['rtmps://a.rtmps.youtube.com/live2', 'abcd-efgh', 'bc1'], [$targets[1]['server'], $targets[1]['key'], $targets[1]['broadcastId']]);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with(explode('?', $r->url())[0], '/v27.0/9100') && $r['status'] === 'LIVE_NOW');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'liveBroadcasts/bind') && str_contains($r->url(), 'id=bc1'));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/555/live_videos') || ($r->method() === 'POST' && str_contains($r->url(), 'liveBroadcasts?')));
        $this->assertSame(['live', 'live'], SocialPost::orderBy('platform')->pluck('status')->all());
    }

    public function test_a_live_made_ahead_that_was_removed_on_the_platform_gives_way_to_a_new_one(): void
    {
        $this->fakePlatforms();
        $room = $this->madeAhead();
        StreamLicense::factory()->for($this->host)->ready('', 47813)->create();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 18:55', 'Asia/Manila'));
        $this->broadcast = 'complete';

        $this->postJson(route('meet.live.begin'), ['code' => $room->code, 'title' => 'Christmas baking class', 'destinations' => [$this->channel->id]])->assertOk();

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), 'liveBroadcasts?'));
        $post = SocialPost::where('platform', 'youtube')->sole();
        $this->assertSame(['failed', 'The live video made ahead on YouTube can’t be used any more.'], [$post->status, $post->error]);
    }

    /** A meeting on Sat, Dec 26, 7 PM, with its lives made ahead on the Page and the channel. */
    private function madeAhead(): MeetRoom
    {
        $this->actingAs($this->host)->post(route('meetings.store'), $this->form(['lives' => [$this->page->id, $this->channel->id]]))->assertSessionMissing('error');
        $this->assertSame(2, SocialPost::where('status', 'scheduled')->count());

        return MeetRoom::sole();
    }

    /** Starts counting the requests sent from here (the fakes stay). */
    private function forgetRequests(): void
    {
        Http::fake();
    }

    private function fakePlatforms(): void
    {
        Http::fake([
            'graph.facebook.com/v27.0/555/live_videos' => Http::response(['id' => '9100']),
            'graph.facebook.com/v27.0/9100*' => fn (Request $r) => match (true) {
                $r->method() === 'GET' && str_contains((string) $r['fields'], 'status') => Http::response(['status' => 'SCHEDULED_UNPUBLISHED', 'secure_stream_url' => 'rtmps://live-api-s.facebook.com:443/rtmp/FB-9100-0-Abc?s_bl=1', 'permalink_url' => '/liabakes/videos/9100/']),
                $r->method() === 'GET' => Http::response(['permalink_url' => '/liabakes/videos/9100/', 'id' => '9100']),
                default => Http::response(['success' => true]),
            },
            'www.googleapis.com/youtube/v3/liveBroadcasts/bind*' => Http::response(['id' => 'bc1']),
            'www.googleapis.com/youtube/v3/liveBroadcasts*' => fn (Request $r) => match ($r->method()) {
                'POST' => Http::response(['id' => 'bc1']),
                'GET' => Http::response(['items' => [['id' => 'bc1', 'status' => ['lifeCycleStatus' => $this->broadcast]]]]),
                'PUT' => Http::response(['id' => 'bc1']),
                default => Http::response('', 204),
            },
            'www.googleapis.com/youtube/v3/liveStreams*' => Http::response(['id' => 'st1', 'cdn' => ['ingestionInfo' => [
                'streamName' => 'abcd-efgh', 'ingestionAddress' => 'rtmp://a.rtmp.youtube.com/live2', 'rtmpsIngestionAddress' => 'rtmps://a.rtmps.youtube.com/live2',
            ]]]),
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'renewed', 'expires_in' => 3600]),
        ]);
    }

    /**
     * The meeting form with its lives part.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Christmas baking class',
            'description' => 'Ube cake and leche flan.',
            'date' => '2026-12-26',
            'time' => '19:00',
            'duration' => 60,
            'livesForm' => '1',
            'lives' => [],
            'livePrivacy' => 'public',
        ], $overrides);
    }
}
