<?php

namespace Tests\Feature\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The dynamic engine: up to 10 people a room is peer-to-peer; the 11th moves
 * a room that may use credits (useCredits, a paid owner with credits, LiveKit
 * set up) to LiveKit; after 2 minutes back at 10 or fewer it moves back.
 * LiveKit time is counted (livekitSeconds) and paid with credits: the host is
 * told what is left, warned near the end, and when they run out the meeting
 * ends after 5 minutes unless more are bought. LiveKit's server API is faked.
 */
class EngineSwitchTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
        $this->freezeSecond();
        $this->withLiveKit();
    }

    public function test_the_eleventh_person_moves_a_credit_room_to_livekit(): void
    {
        $room = $this->creditRoom();
        $host = $this->joinAsHost($room);
        $this->fillWithGuests($room, 9);

        $this->assertSame('p2p', $room->fresh()->engine);
        $this->assertSame('p2p', $this->poll($host)->assertOk()->json('data.room.engine'));

        $eleventh = $this->joinAsGuest($room, 'Guest 10');

        $this->assertSame('livekit', $eleventh['room']['engine']);
        $fresh = $room->fresh();
        $this->assertSame('livekit', $fresh->engine);
        $this->assertNotNull($fresh->engineAt);
        $this->assertSame(11, MeetParticipant::where('roomId', $room->id)->where('status', 'in')->where('engine', 'livekit')->count());
        $this->assertSame('livekit', $this->poll($host)->assertOk()->json('data.room.engine'));
        $this->assertSame('livekit', MeetSession::where('roomId', $room->id)->sole()->engine);
    }

    public function test_a_room_whose_owner_has_no_credits_stays_at_ten(): void
    {
        $room = $this->creditRoom(credits: 0);
        $this->joinAsHost($room);
        $this->fillWithGuests($room, 9);

        $this->join($room, 'Guest 10')->assertStatus(409)
            ->assertJsonPath('message', 'This meeting is full (10 people on the host’s plan). Try again in a little while.');
        $this->assertSame('p2p', $room->fresh()->engine);
    }

    public function test_a_room_that_does_not_use_credits_stays_at_ten(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $this->giveCredits($owner, 50);
        $room = $this->meetRoom($owner);
        $this->joinAsHost($room);
        $this->fillWithGuests($room, 9);

        $this->join($room, 'Guest 10')->assertStatus(409);
        $this->assertSame('p2p', $room->fresh()->engine);
    }

    public function test_free_accounts_cant_grow_even_with_credits(): void
    {
        $room = $this->creditRoom(User::factory()->create());
        $this->joinAsHost($room);
        $this->fillWithGuests($room, 2);

        $this->join($room, 'Guest 3')->assertStatus(409)
            ->assertJsonPath('message', 'This meeting is full (3 people on the host’s plan). Try again in a little while.');
        $this->assertSame('p2p', $room->fresh()->engine);
    }

    public function test_with_livekit_switched_off_a_credit_meeting_stays_at_ten(): void
    {
        config(['meetly.livekit.enabled' => false]); // the keys are still set
        $room = $this->creditRoom();
        $host = $this->joinAsHost($room);
        $this->fillWithGuests($room, 9);

        $this->join($room, 'Guest 10')->assertStatus(409);
        $this->assertSame('p2p', $room->fresh()->engine);
        $this->poll($host)->assertOk()->assertJsonPath('data.credits', null);
        Http::assertNothingSent();
    }

    public function test_a_meeting_on_livekit_moves_back_when_livekit_is_switched_off(): void
    {
        $room = $this->creditRoom();
        $host = $this->joinAsHost($room);
        $this->fillWithGuests($room, 10);
        $this->assertSame('livekit', $room->fresh()->engine);
        config(['meetly.livekit.enabled' => false]);

        $this->poll($host)->assertOk()->assertJsonPath('data.room.engine', 'p2p');

        $this->assertSame('p2p', $room->fresh()->engine);
    }

    public function test_the_host_of_a_full_meeting_is_pointed_to_a_webinar(): void
    {
        config(['meetly.livekit.enabled' => false]);
        $room = $this->creditRoom();
        $host = $this->joinAsHost($room);
        $this->fillWithGuests($room, 8);
        $room->forceFill(['settings' => array_merge((array) $room->settings, ['lobby' => true])])->save();
        $waiting = $this->joinAsGuest($room, 'Ana');
        $room->forceFill(['settings' => array_merge((array) $room->settings, ['lobby' => false])])->save();
        $this->fillWithGuests($room, 1, from: 9);

        $this->hostAction($host, ['action' => 'admit', 'peerId' => $waiting['peerId']])->assertStatus(409)
            ->assertJsonPath('message', 'The meeting is full (10 people). For more, make it a webinar on your Meetings page.');
    }

    public function test_a_credit_room_holds_at_most_the_hosts_max_people(): void
    {
        $room = $this->creditRoom(maxPeople: 12);
        $this->joinAsHost($room);
        $this->fillWithGuests($room, 11);

        $this->join($room, 'Guest 12')->assertStatus(409)
            ->assertJsonPath('message', 'This meeting is full (12 people). Try again in a little while.');
        $this->assertSame(12, MeetRooms::presentCount((int) $room->id));
        $this->assertSame(12, MeetRooms::maxPeople($room));
    }

    public function test_max_people_is_kept_between_11_and_100(): void
    {
        $this->assertSame(11, MeetRooms::maxPeople($this->creditRoom(maxPeople: 4)));
        $this->assertSame(100, MeetRooms::maxPeople($this->creditRoom(maxPeople: 500)));
        $this->assertSame(10, MeetRooms::maxPeople($this->creditRoom(maxPeople: 60, credits: 0)));
    }

    public function test_the_room_moves_back_after_two_minutes_at_ten_or_fewer(): void
    {
        $room = $this->creditRoom();
        $host = $this->joinAsHost($room);
        $guests = $this->fillWithGuests($room, 10);
        $this->assertSame('livekit', $room->fresh()->engine);
        $name = 'meetly-'.$room->id.'-'.$room->fresh()->sessionId;

        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($guests[0]))->assertOk();
        $this->poll($host)->assertOk()->assertJsonPath('data.room.engine', 'livekit');
        $this->assertNotNull($room->fresh()->smallSince);

        $this->travel(MeetRooms::DOWN_AFTER - 1)->seconds();
        $this->poll($host)->assertOk()->assertJsonPath('data.room.engine', 'livekit');
        Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/DeleteRoom'));

        $this->travel(2)->seconds();
        $this->poll($host)->assertOk()->assertJsonPath('data.room.engine', 'p2p');

        $fresh = $room->fresh();
        $this->assertSame('p2p', $fresh->engine);
        $this->assertNull($fresh->smallSince);
        $this->assertSame('p2p', MeetParticipant::where('peerId', $host['peerId'])->sole()->engine);
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/twirp/livekit.RoomService/DeleteRoom') && $request['room'] === $name);
    }

    public function test_growing_again_resets_the_two_minute_count(): void
    {
        $room = $this->creditRoom();
        $host = $this->joinAsHost($room);
        $guests = $this->fillWithGuests($room, 10);

        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($guests[0]))->assertOk();
        $this->poll($host)->assertOk();
        $this->assertNotNull($room->fresh()->smallSince);

        $this->joinAsGuest($room, 'Late guest');

        $this->assertNull($room->fresh()->smallSince);
        $this->assertSame('livekit', $room->fresh()->engine);
    }

    public function test_an_old_big_room_starts_small_and_grows_on_credits(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $this->giveCredits($owner, 50);
        $room = $this->meetRoom($owner, ['engine' => 'livekit']);
        $settings = (array) $room->settings;
        unset($settings['useCredits']); // saved before rooms had the setting
        $room->forceFill(['settings' => $settings])->save();

        $this->assertTrue($room->settingsArray()['useCredits']);
        $host = $this->joinAsHost($room);

        $this->assertSame('p2p', $host['room']['engine']);
        $this->assertSame('p2p', $room->fresh()->engine);
        $this->fillWithGuests($room, 10);
        $this->assertSame('livekit', $room->fresh()->engine);
    }

    public function test_livekit_time_is_counted_only_while_on_livekit(): void
    {
        $room = $this->creditRoom();
        $host = $this->joinAsHost($room);
        $guests = $this->fillWithGuests($room, 9);

        $this->travel(10)->seconds();
        $this->poll($host)->assertOk();
        $this->poll($guests[0])->assertOk();
        $me = MeetParticipant::where('peerId', $host['peerId'])->sole();
        $this->assertSame(10, (int) $me->seconds);
        $this->assertSame(0, (int) $me->livekitSeconds);

        $this->joinAsGuest($room, 'Guest 10');
        $this->assertSame('livekit', $room->fresh()->engine);
        $this->travel(15)->seconds();
        $this->poll($host)->assertOk();
        $this->poll($guests[0])->assertOk();

        $me->refresh();
        $this->assertSame(25, (int) $me->seconds);
        $this->assertSame(15, (int) $me->livekitSeconds);

        $this->travel(5)->seconds();
        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($guests[0]))->assertOk();
        $guest = MeetParticipant::where('peerId', $guests[0]['peerId'])->sole();
        $this->assertSame(20, (int) $guest->livekitSeconds);
    }

    public function test_a_credit_room_may_run_the_long_credit_length(): void
    {
        $room = $this->creditRoom();
        $this->joinAsHost($room);
        $session = MeetSession::where('roomId', $room->id)->sole();
        $this->assertSame((int) config('plans.credits.maxSessionMinutes'), (int) round($session->startedAt->diffInMinutes($session->endsAt)));

        $plain = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $this->joinAsHost($plain);
        $session = MeetSession::where('roomId', $plain->id)->sole();
        $this->assertSame((int) config('plans.plans.starter.maxMeetingMinutes'), (int) round($session->startedAt->diffInMinutes($session->endsAt)));
    }

    public function test_the_host_sees_the_credits_left_and_guests_do_not(): void
    {
        $room = $this->creditRoom(credits: 20);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $credits = $this->poll($host)->assertOk()->json('data.credits');
        $this->assertEquals(20, $credits['left']);
        $this->assertSame(1200, $credits['minutesLeft']);
        $this->assertFalse($credits['large']);
        $this->assertFalse($credits['warn']);
        $this->assertFalse($credits['grace']);
        $this->poll($ana)->assertOk()->assertJsonPath('data.credits', null);

        $plain = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $plainHost = $this->joinAsHost($plain);
        $this->poll($plainHost)->assertOk()->assertJsonPath('data.credits', null);
    }

    public function test_the_host_is_warned_with_ten_minutes_left_at_this_size(): void
    {
        $room = $this->creditRoom(credits: 100 / 60);
        $host = $this->joinAsHost($room);
        $this->fillWithGuests($room, 10);

        $credits = $this->poll($host)->assertOk()->json('data.credits');

        $this->assertTrue($credits['large']);
        $this->assertSame(11, $credits['people']);
        $this->assertSame(9, $credits['runwayMinutes']);
        $this->assertTrue($credits['warn']);
        $this->assertFalse($credits['grace']);
    }

    public function test_when_credits_run_out_the_meeting_ends_after_the_grace(): void
    {
        $room = $this->creditRoom(credits: 2);
        $host = $this->joinAsHost($room);
        $this->fillWithGuests($room, 10);
        $this->spendLargeRoomMinutes($room, 120);
        $this->travel(MeetSessions::CREDITS_CACHE + 1)->seconds();

        $data = $this->poll($host)->assertOk()->json('data');
        $this->assertSame('credits', $data['limit']['reason']);
        $this->assertSame(MeetSessions::GRACE_MINUTES * 60, $data['limit']['left']);
        $this->assertSame('The host’s credits have run out: this meeting ends in a few minutes unless more are added.', $data['limit']['message']);
        $this->assertTrue($data['credits']['grace']);
        $this->assertEquals(0, $data['credits']['left']);

        $this->travel(MeetSessions::GRACE_MINUTES)->minutes();
        $this->travel(1)->seconds();
        $this->poll($host)->assertOk()
            ->assertJsonPath('data.status', 'ended')
            ->assertJsonPath('data.message', 'The host’s credits ran out, so the meeting ended. Hosts can buy more credits under Billing.');
        $this->assertSame('credits', MeetSession::where('roomId', $room->id)->sole()->endReason);
        $this->assertSame('p2p', $room->fresh()->engine);
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/twirp/livekit.RoomService/DeleteRoom'));
    }

    public function test_buying_credits_clears_the_grace(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->creditRoom($owner, credits: 2);
        $host = $this->joinAsHost($room);
        $this->fillWithGuests($room, 10);
        $this->spendLargeRoomMinutes($room, 120);
        $this->travel(MeetSessions::CREDITS_CACHE + 1)->seconds();
        $this->assertTrue($this->poll($host)->assertOk()->json('data.credits.grace'));

        $this->giveCredits($owner, 20);
        MeetSessions::forgetCredits($owner);

        $data = $this->poll($host)->assertOk()->json('data');
        $this->assertNull($data['limit']);
        $this->assertFalse($data['credits']['grace']);
        $this->assertNull(MeetSession::where('roomId', $room->id)->sole()->graceAt);
        $this->assertSame('live', MeetRoom::whereKey($room->id)->value('status'));
    }

    public function test_credits_granted_by_support_reach_a_running_meeting_at_once(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->creditRoom($owner, credits: 2);
        $host = $this->joinAsHost($room);
        $this->fillWithGuests($room, 10);
        $this->spendLargeRoomMinutes($room, 120);
        $this->travel(MeetSessions::CREDITS_CACHE + 1)->seconds();
        $this->assertTrue($this->poll($host)->assertOk()->json('data.credits.grace'));

        app(Subscriptions::class)->grantCredits($owner, 20, 365, 'Goodwill');

        $data = $this->poll($host)->assertOk()->json('data');
        $this->assertFalse($data['credits']['grace']);
        $this->assertNull(MeetSession::where('roomId', $room->id)->sole()->graceAt);
    }
}
