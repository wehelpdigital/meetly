<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMedia;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\RecordedWebinars;
use App\Services\Meet\WebinarCast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Recordings\MakesRecordings;
use Tests\TestCase;

/**
 * Pre-recorded webinars: scheduling one (paid plans, one of the owner's own
 * videos, a set time, the video's length), the feed the server writes for
 * the audience (what it says, and when it is written again), playing by the
 * clock (soon → live → ended), webinar time with no host in the room, and
 * the video staying in the library while a webinar still plays it.
 */
class RecordedWebinarsTest extends TestCase
{
    use MakesMeetings;
    use MakesRecordings;
    use RefreshDatabase;

    private const LIVE_FORM = ['title' => 'Product launch', 'maxPeople' => 200, 'duration' => 90, 'date' => '2027-03-01', 'time' => '19:00'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Storage::fake(MediaStorage::diskName());
        MeetRooms::flush();
        $this->freezeSecond();
        // a chat line's write that waits for the storage runs after the answer: here the next poll does it
        $this->withoutDefer();
    }

    /** A Starter owner's webinar that plays a $seconds video, starting in $startsIn seconds. */
    private function recordedWebinar(int $startsIn = 60, int $seconds = 600, ?User $owner = null, int $minutes = 600): MeetRoom
    {
        $owner ??= User::factory()->onPlan('starter')->create();
        $video = $this->makeMedia($owner, ['name' => 'Launch talk.mp4', 'durationMs' => $seconds * 1000]);

        return $this->webinarRoom($owner, [
            'webinarKind' => 'recorded',
            'videoMediaId' => $video->id,
            'videoSeconds' => $seconds,
            'scheduledAt' => now()->addSeconds($startsIn),
            'durationMinutes' => (int) ceil($seconds / 60),
        ], minutes: $minutes);
    }

    /** @return array<string, mixed> */
    private function feed(MeetRoom $room): array
    {
        return json_decode(MediaStorage::disk()->get(WebinarCast::FOLDER.'/'.$this->liveRun($room)->castKey.'/feed.json'), true);
    }

    private function liveRun(MeetRoom $room): MeetSession
    {
        return MeetSession::where('roomId', $room->id)->latest('id')->firstOrFail();
    }

    /** @param array<string, mixed> $joined */
    private function chat(array $joined, string $body): TestResponse
    {
        return $this->postJson(route('meet-api.chat'), ['body' => $body], $this->peerHeaders($joined))->assertOk();
    }

    /** @return array<string, mixed> the fields of the schedule form for a pre-recorded webinar */
    private function recordedForm(MeetMedia $video, array $more = []): array
    {
        return array_merge([
            'title' => 'Product launch', 'maxPeople' => 200, 'webinarKind' => 'recorded', 'videoMediaId' => $video->id,
            'videoSeconds' => 2537, 'date' => now('Asia/Manila')->addDay()->format('Y-m-d'), 'time' => '19:00',
        ], $more);
    }

    // ------------------------------------------------------------------
    // Scheduling
    // ------------------------------------------------------------------

    public function test_a_paid_plan_schedules_one_that_runs_as_long_as_its_video(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $video = $this->makeMedia($user, ['name' => 'Launch talk.mp4', 'durationMs' => 2_536_400]);

        $this->actingAs($user)->post(route('webinars.store'), $this->recordedForm($video, ['lobby' => '1', 'duration' => 30]))
            ->assertSessionHasNoErrors()->assertRedirect(route('meetings.show', MeetRoom::query()->latest('id')->value('id')).'#form');

        $room = MeetRoom::sole();
        $this->assertSame(['recorded', $video->id, 2537, 43], [$room->webinarKind, $room->videoMediaId, $room->videoSeconds, $room->durationMinutes]);
        $this->assertTrue($room->isRecordedWebinar());
        $this->assertFalse($room->settingsArray()['lobby'], 'Nobody is there to let people in.');
        $this->assertSame(now('Asia/Manila')->addDay()->format('Y-m-d').' 19:00', $room->scheduledAt->timezone('Asia/Manila')->format('Y-m-d H:i'));

        $this->actingAs($user)->get(route('webinars.index'))->assertOk()
            ->assertSee('Pre-recorded video')
            ->assertSee('Launch talk.mp4')
            ->assertSee(route('billing.index').'#storage', false);
    }

    public function test_a_free_account_sees_the_choice_but_cannot_schedule_one(): void
    {
        $user = User::factory()->create();
        $video = $this->makeMedia($user);

        $this->actingAs($user)->get(route('webinars.index'))->assertOk()
            ->assertSee('Pre-recorded video')
            ->assertSee('Pre-recorded webinars come with the Starter plan and up.');
        $this->actingAs($user)->from(route('webinars.index'))->post(route('webinars.store'), $this->recordedForm($video))
            ->assertSessionHasErrors(['webinarKind' => 'Pre-recorded webinars come with the Starter plan and up. Upgrade under Billing to schedule one.']);
        $this->assertSame(0, MeetRoom::count());
    }

    public function test_it_needs_a_time_to_come_and_one_of_the_owners_own_videos_every_phone_plays(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $mine = $this->makeMedia($user);
        $cases = [
            'no date' => [['date' => '', 'time' => ''], 'date', 'A pre-recorded webinar plays at a set time: pick its date and time.'],
            'in the past' => [['date' => now('Asia/Manila')->subDay()->format('Y-m-d')], 'date', 'That time has passed: pick when the video should play.'],
            'someone else’s video' => [['videoMediaId' => $this->makeMedia(User::factory()->create())->id], 'videoMediaId', 'Pick one of your own videos (an MP4 file, so it plays on every phone).'],
            'a WebM video' => [['videoMediaId' => $this->makeMedia($user, ['mime' => 'video/webm'])->id], 'videoMediaId', 'Pick one of your own videos (an MP4 file, so it plays on every phone).'],
            'no video' => [['videoMediaId' => ''], 'videoMediaId', 'Pick the video the webinar plays, or upload one.'],
            'too long' => [['videoMediaId' => $this->makeMedia($user, ['durationMs' => 9 * 3600 * 1000])->id], 'videoSeconds', 'A webinar can run up to 8 hours: pick a shorter video.'],
            'too long, as the page read it' => [['videoMediaId' => $this->makeMedia($user, ['durationMs' => null])->id, 'videoSeconds' => 8 * 3600 + 1], 'videoSeconds', 'A webinar can run up to 8 hours: pick a shorter video.'],
        ];

        foreach ($cases as $case => [$fields, $field, $message]) {
            $this->actingAs($user)->from(route('webinars.index'))->post(route('webinars.store'), $this->recordedForm($mine, $fields))
                ->assertRedirect(route('webinars.index'))
                ->assertSessionHasErrors([$field => $message], null, 'default');
            $this->assertSame(0, MeetRoom::count(), $case);
        }
    }

    public function test_live_webinars_are_scheduled_as_before(): void
    {
        $user = User::factory()->onPlan('starter')->create();

        $this->actingAs($user)->post(route('webinars.store'), self::LIVE_FORM + ['lobby' => '1'])->assertSessionHasNoErrors();

        $room = MeetRoom::sole();
        $this->assertSame(['live', null, null, 90], [$room->webinarKind, $room->videoMediaId, $room->videoSeconds, $room->durationMinutes]);
        $this->assertTrue($room->settingsArray()['lobby']);
        $this->assertFalse(RecordedWebinars::isRecorded($room));
    }

    public function test_a_video_a_webinar_still_plays_stays_in_the_library_until_it_is_over(): void
    {
        $room = $this->recordedWebinar(startsIn: 3600, seconds: 600);
        $owner = User::findOrFail($room->usersId);
        $recording = $this->makeRecording($owner, [], MeetMedia::findOrFail($room->videoMediaId));

        $this->actingAs($owner)->postJson(route('media.action'), ['id' => $room->videoMediaId, 'action' => 'delete'])
            ->assertStatus(409)->assertJsonPath('message', fn (string $m) => str_contains($m, 'Your webinar “Weekly team sync”') && str_contains($m, 'plays this video'));
        $this->actingAs($owner)->postJson(route('recordings.action', $recording->id), ['action' => 'delete'])->assertStatus(409);
        $this->assertSame('active', MeetMedia::findOrFail($room->videoMediaId)->delete_status);

        $this->travel(3600 + 601)->seconds();
        $this->actingAs($owner)->postJson(route('media.action'), ['id' => $room->videoMediaId, 'action' => 'delete'])->assertOk();
        $this->assertSame('deleted', MeetMedia::findOrFail($room->videoMediaId)->delete_status);
    }

    // ------------------------------------------------------------------
    // Playing by the clock, with nobody hosting
    // ------------------------------------------------------------------

    public function test_it_plays_by_the_clock(): void
    {
        $room = $this->recordedWebinar(startsIn: 60, seconds: 600);
        $this->assertSame('soon', RecordedWebinars::state($room));

        $this->travel(60)->seconds();
        $this->assertSame('live', RecordedWebinars::state($room));

        $this->travel(599)->seconds();
        $this->assertSame('live', RecordedWebinars::state($room));
        $this->travel(1)->seconds();
        $this->assertSame('ended', RecordedWebinars::state($room));
        $this->assertTrue(RecordedWebinars::isOver($room));
    }

    public function test_the_first_person_in_makes_the_feed_the_audience_reads(): void
    {
        $room = $this->recordedWebinar(startsIn: 60, seconds: 600);

        $ana = $this->joinAsGuest($room, 'Ana');

        $this->assertSame(['watch', 'soon'], [$ana['room']['engine'], $ana['cast']['state']]);
        $key = $this->liveRun($room)->castKey;
        $this->assertStringContainsString('live/'.$key.'/feed.json', $ana['cast']['url']);
        $feed = $this->feed($room);
        $this->assertSame(['soon', null, null, null, 1, []], [$feed['state'], $feed['startedAt'], $feed['take'], $feed['message'], $feed['count'], $feed['people']]);
        $this->assertSame([$room->scheduledAt->getTimestampMs(), 600], [$feed['recorded']['startAt'], $feed['recorded']['duration']]);
        $this->assertStringContainsString('/media/public/'.$room->videoMediaId.'/', $feed['recorded']['url']);
        $this->assertSame(now()->addHours(12)->getTimestampMs(), $feed['recorded']['until']);
        $this->assertSame('Weekly team sync', $feed['room']['title']);
        $this->assertSame(now()->getTimestampMs(), $feed['at']);

        // the audience's page asks the server only every half minute
        $this->poll($ana)->assertOk()->assertJsonPath('data.cast.state', 'soon');
    }

    public function test_the_feed_is_written_again_for_chat_people_and_the_start(): void
    {
        $room = $this->recordedWebinar(startsIn: 60, seconds: 600);
        $ana = $this->joinAsGuest($room, 'Ana');

        // a chat line a while after the last write: at once
        $this->travel(5)->seconds();
        $this->chat($ana, 'Hello from Cebu!');
        $this->assertSame(['Hello from Cebu!'], array_column($this->feed($room)['chat'], 'body'));

        // another right after: the storage takes a write a second, so it waits for the next request after 2 seconds
        $this->chat($ana, 'Excited!');
        $this->assertCount(1, $this->feed($room)['chat']);
        $this->assertNotNull($this->liveRun($room)->castDueAt);
        $this->travel(2)->seconds();
        $this->poll($ana)->assertOk();
        $this->assertSame(['Hello from Cebu!', 'Excited!'], array_column($this->feed($room)['chat'], 'body'));

        // people coming in: within 10 seconds
        $this->joinAsGuest($room, 'Ben');
        $this->assertSame(1, $this->feed($room)['count']);
        $this->travel(10)->seconds();
        $this->poll($ana)->assertOk();
        $this->assertSame(2, $this->feed($room)['count']);

        // the video starts: the next request says so
        $this->travel(44)->seconds();
        $this->poll($ana)->assertOk()->assertJsonPath('data.cast.state', 'live');
        $feed = $this->feed($room);
        $this->assertSame(['live', $room->scheduledAt->getTimestampMs()], [$feed['state'], $feed['startedAt']]);
        $this->assertSame('live', $this->liveRun($room)->castState);
    }

    public function test_a_private_message_to_the_hosts_stays_out_of_the_feed(): void
    {
        $room = $this->recordedWebinar(startsIn: 60, seconds: 600);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $this->travel(5)->seconds();

        $this->postJson(route('meet-api.chat'), ['body' => 'My order number is 1234', 'to' => $host['peerId']], $this->peerHeaders($ana))
            ->assertOk();
        $this->travel(3)->seconds();
        $this->chat($ana, 'Hello from Cebu!');
        $this->travel(3)->seconds();
        $this->poll($ana)->assertOk();

        // the whole audience reads the feed: the line for everyone is in it, the private one is not
        $bodies = array_column($this->feed($room)['chat'], 'body');
        $this->assertContains('Hello from Cebu!', $bodies);
        $this->assertNotContains('My order number is 1234', $bodies);
        $this->assertStringNotContainsString('1234', (string) json_encode($this->feed($room)));
    }

    public function test_it_ends_with_its_video_and_nobody_new_comes_in(): void
    {
        $room = $this->recordedWebinar(startsIn: 60, seconds: 600);
        $ana = $this->joinAsGuest($room, 'Ana');
        $this->travel(60 + 200)->seconds();

        // someone who comes late is let in, in the middle of it
        $ben = $this->joinAsGuest($room, 'Ben');
        $this->assertSame('live', $ben['cast']['state']);

        $this->travel(400 + 3)->seconds();
        $this->poll($ben)->assertOk()
            ->assertJsonPath('data.status', 'ended')
            ->assertJsonPath('data.message', 'The video came to its end. Thanks for watching!');
        $this->poll($ana)->assertOk()->assertJsonPath('data.status', 'ended');
        $this->assertSame('finished', $this->liveRun($room)->endReason);
        $this->assertSame('ended', $this->feed($room)['state']);

        $this->join($room, 'Cara')->assertStatus(410)->assertJsonPath('message', 'This webinar has ended. Thanks for coming!');

        // the feed goes from the storage a little later; the video stays in the library
        $key = $this->liveRun($room)->castKey;
        $this->travel(121)->seconds(); // WebinarCast keeps it 2 minutes for pages still reading it
        WebinarCast::sweep();
        $this->assertFalse(MediaStorage::disk()->exists(WebinarCast::FOLDER.'/'.$key.'/feed.json'));
        $this->assertTrue(MeetMedia::findOrFail($room->videoMediaId)->exists());
    }

    public function test_webinar_time_is_spent_while_the_video_plays_to_more_than_the_plan_holds_with_no_host(): void
    {
        $room = $this->recordedWebinar(startsIn: 60, seconds: 600, minutes: 120);
        $people = $this->fillWithGuests($room, 14);

        // waiting for it to start is free
        $this->pass(40, $people);
        $this->assertSame(0, $this->liveRun($room)->webinarSeconds);

        $this->travel(20)->seconds();
        $this->pass(140, $people);
        $this->assertSame([120, 2], [$this->liveRun($room)->webinarSeconds, $this->liveRun($room)->chargedMinutes]);
    }

    public function test_an_audience_the_plan_holds_watches_for_free(): void
    {
        $room = $this->recordedWebinar(startsIn: 0, seconds: 600, minutes: 120);
        $people = $this->fillWithGuests($room, 9);

        $this->pass(120, $people);

        $this->assertSame(0, $this->liveRun($room)->webinarSeconds);
    }

    // ------------------------------------------------------------------
    public function test_the_audience_gets_the_product_and_the_comment_the_hosts_put_on_the_screen(): void
    {
        $room = $this->recordedWebinar(startsIn: 0, seconds: 600);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $this->assertNull($this->feed($room)['onscreen']);

        $epoch = (int) $room->fresh()->epochMs;
        $stageNow = fn (): float => (now()->getTimestampMs() - $epoch) / 1000;
        $product = ['id' => 7, 'name' => 'Cloud Runner Shoes', 'price' => '₱1,299', 'code' => 'SHOES1', 'url' => 'https://meetly.test/go/abc', 'style' => 'card', 'notes' => 'not for the audience'];
        $comment = ['key' => 'y1', 'src' => 'youtube', 'name' => 'Ana Santos', 'body' => 'Hello from Cebu!', 'style' => 'bubble'];
        $stage = fn (array $more): TestResponse => $this->postJson(route('meet-api.scene'), ['scene' => ['layout' => 'grid'] + $more], $this->peerHeaders($host))->assertOk();

        // shown: the next write of the feed has them, as the stage has them
        $this->travel(5)->seconds();
        $shownAt = $stageNow();
        $stage(['product' => $product + ['at' => $shownAt], 'comment' => $comment + ['at' => $shownAt, 'until' => $shownAt + 12]]);
        $on = $this->feed($room)['onscreen'];
        $this->assertSame($epoch, $on['epochMs']);
        $this->assertSame(['Cloud Runner Shoes', 'SHOES1', 'https://meetly.test/go/abc'], [$on['product']['name'], $on['product']['code'], $on['product']['url']]);
        $this->assertArrayNotHasKey('notes', $on['product']);
        $this->assertSame(['Hello from Cebu!', 'youtube'], [$on['comment']['body'], $on['comment']['src']]);

        // taken off: still in the feed while it leaves, then left out
        $this->travel(5)->seconds();
        $stage(['product' => $product + ['at' => $shownAt, 'out' => $stageNow()], 'comment' => $comment + ['at' => $shownAt, 'until' => $shownAt + 12]]);
        $this->assertNotNull($this->feed($room)['onscreen']['product']);
        $this->travel(70)->seconds();
        $this->chat($ana, 'Where can I buy it?');
        $this->assertNull($this->feed($room)['onscreen']);
    }

    public function test_the_audience_gets_how_many_are_left_and_a_limited_time_price_that_takes_the_product_off(): void
    {
        $room = $this->recordedWebinar(startsIn: 0, seconds: 600);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $epoch = (int) $room->fresh()->epochMs;

        $this->travel(5)->seconds();
        $t = (now()->getTimestampMs() - $epoch) / 1000;
        $product = [
            'id' => 7, 'name' => 'Cloud Runner Shoes', 'price' => '₱1,299', 'url' => 'https://meetly.test/go/abc', 'at' => $t,
            'stock' => 3, 'showStock' => 1, 'stockAnim' => 'heartbeat', 'sale' => ['price' => '₱999', 'until' => $t + 60, 'after' => 'hide'], 'box' => [0.6, 0.5, 0.3, 0.3],
        ];
        $this->postJson(route('meet-api.scene'), ['scene' => ['layout' => 'grid', 'product' => $product]], $this->peerHeaders($host))->assertOk();
        $on = $this->feed($room)['onscreen']['product'];
        $this->assertSame([3, 1, 'heartbeat', '₱999', [0.6, 0.5, 0.3, 0.3]], [$on['stock'], $on['showStock'], $on['stockAnim'], $on['sale']['price'], $on['box']]);

        // its price ends and takes it off: left out of the feed a minute later
        $this->travel(60 + 65)->seconds();
        $this->chat($ana, 'Is it still ₱999?');
        $this->assertNull($this->feed($room)['onscreen']);
    }

    // The people on the stage
    // ------------------------------------------------------------------

    public function test_the_owners_page_gets_the_video_and_sends_nothing(): void
    {
        $room = $this->recordedWebinar(startsIn: 60, seconds: 600);
        $owner = User::findOrFail($room->usersId);

        $this->actingAs($owner)->get(route('room', $room->code))->assertOk()
            ->assertViewHas('config', fn (array $c) => $c['webinar']['recorded']['mediaId'] === $room->videoMediaId
                && str_contains($c['webinar']['recorded']['url'], '/media/public/') && $c['webinar']['recorded']['duration'] === 600);
        auth()->logout();
        $this->get(route('room', $room->code))->assertOk()
            ->assertViewHas('config', fn (array $c) => ! isset($c['webinar']['recorded']['url']) && $c['webinar']['recorded']['startAt'] === $room->scheduledAt->getTimestampMs());

        $host = $this->joinAsHost($room);
        $this->postJson(route('meet-api.cast'), ['action' => 'open'], $this->peerHeaders($host))->assertStatus(409);
        $this->poll($host)->assertOk()
            ->assertJsonPath('data.cast.state', 'soon')
            ->assertJsonPath('data.cast.recorded', true);

        $ana = $this->joinAsGuest($room, 'Ana');
        $this->postJson(route('meet-api.stage'), ['action' => 'hand'], $this->peerHeaders($ana))
            ->assertStatus(409)->assertJsonPath('message', 'This webinar plays a video, so nobody comes up to talk. Write in the chat instead.');

        // the owner is in the feed's people, on the stage
        $this->travel(10)->seconds();
        $this->poll($ana)->assertOk();
        $this->assertSame(['Host'], array_column($this->feed($room)['people'], 'name'));
    }

    /**
     * Everyone asks the server every 20 seconds for $seconds.
     *
     * @param  list<array<string, mixed>>  $people
     */
    private function pass(int $seconds, array $people): void
    {
        for ($i = 0; $i < intdiv($seconds, 20); $i++) {
            $this->travel(20)->seconds();
            foreach ($people as $someone) {
                $this->poll($someone)->assertOk();
            }
        }
    }
}
