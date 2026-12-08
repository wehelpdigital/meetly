<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The room's live API (/api/meet/v1): joining by code (passcode, waiting
 * room), the owner's plan caps on people, live sessions (opened with the
 * plan's endsAt, closed when the last person leaves), attendee seconds,
 * the countdown and the friendly end at the plan's time limit, chat and
 * signals between peers.
 */
class MeetApiTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
        $this->freezeSecond();
        $this->withoutLiveKit();
    }

    public function test_a_guest_joins_by_code_and_sees_the_room(): void
    {
        $room = $this->meetRoom(User::factory()->create(), ['title' => 'Design review']);

        $ana = $this->join($room, 'Ana Cruz', ['code' => $room->prettyCode()])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.role', 'guest')
            ->assertJsonPath('data.status', 'in')
            ->assertJsonPath('data.room.title', 'Design review')
            ->assertJsonPath('data.room.settings.maxPeople', 3)
            ->json('data');
        $this->assertNotEmpty($ana['ice']['iceServers']);

        $this->poll($ana)->assertOk()
            ->assertJsonPath('data.status', 'in')
            ->assertJsonPath('data.participants.0.name', 'Ana Cruz')
            ->assertJsonPath('data.limit', null)
            ->assertJsonPath('data.credits', null)
            ->assertJsonPath('data.stage.stage', null);
        $this->assertSame('live', $room->fresh()->status);
    }

    public function test_joining_needs_a_name_and_a_real_code(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        $this->join($room, '')->assertStatus(422)->assertJsonPath('message', 'Type your name to join.');
        $this->postJson(route('meet-api.join'), ['code' => 'zzzzzzzzzz', 'name' => 'Ana'])->assertNotFound();
        $this->poll(['peerId' => 'nobody', 'secret' => 'nothing'])->assertUnauthorized();
    }

    public function test_a_passcode_is_asked_for_and_checked(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner, ['passcode' => 'Sunrise7']);

        $this->join($room)->assertUnauthorized()->assertJsonPath('message', 'This meeting has a passcode. Type it to join.');
        $this->join($room, 'Ana', ['passcode' => 'wrong'])->assertForbidden()->assertJsonPath('message', 'That passcode is not right. Check it with the host.');
        $this->join($room, 'Ana', ['passcode' => 'sunrise7'])->assertOk()->assertJsonPath('data.status', 'in');

        // the host's ticket skips it
        $this->joinAsHost($room);
    }

    public function test_the_waiting_room_holds_guests_until_the_host_lets_them_in(): void
    {
        $room = $this->meetRoom(User::factory()->create(), ['settings' => ['lobby' => true]]);
        $host = $this->joinAsHost($room);
        $this->assertSame('in', $host['status']);

        $ana = $this->joinAsGuest($room, 'Ana');
        $ben = $this->joinAsGuest($room, 'Ben');
        $this->assertSame('waiting', $ana['status']);
        $this->poll($ana)->assertOk()->assertJsonPath('data.status', 'waiting');
        $this->postJson(route('meet-api.chat'), ['body' => 'hello?'], $this->peerHeaders($ana))->assertForbidden();

        $waiting = $this->poll($host)->assertOk()->json('data.waiting');
        $this->assertSame(['Ana', 'Ben'], array_column($waiting, 'name'));
        $this->poll($ana)->assertJsonPath('data.waiting', null);

        $this->hostAction($host, ['action' => 'admit', 'peerId' => $ana['peerId']])->assertOk();
        $this->hostAction($host, ['action' => 'deny', 'peerId' => $ben['peerId']])->assertOk();

        $this->poll($ana)->assertOk()->assertJsonPath('data.status', 'in');
        $this->poll($ben)->assertOk()->assertJsonPath('data.status', 'denied');
        $names = array_column($this->poll($host)->json('data.participants'), 'name');
        $this->assertEqualsCanonicalizing(['Host', 'Ana'], $names);
    }

    public function test_guests_cant_use_the_hosts_controls(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->hostAction($ana, ['action' => 'lock'])->assertForbidden();
        $this->assertNull($room->fresh()->lockedAt);
    }

    public function test_a_locked_meeting_turns_newcomers_away(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create());
        $host = $this->joinAsHost($room);
        $this->hostAction($host, ['action' => 'lock'])->assertOk()->assertJsonPath('data.room.locked', true);

        $this->join($room, 'Late Larry')->assertStatus(423);
    }

    public function test_a_free_meeting_holds_three_people_with_the_host(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        $this->joinAsGuest($room, 'Ana');
        $this->joinAsGuest($room, 'Ben');
        // the host's seat is kept while they are away
        $this->join($room, 'Cora')->assertStatus(409);
        $this->joinAsHost($room);

        $this->join($room, 'Dino')->assertStatus(409)
            ->assertJsonPath('message', 'This meeting is full (3 people on the host’s plan). Try again in a little while.');
        $this->assertSame(3, MeetRooms::presentCount((int) $room->id));
    }

    public function test_a_standard_room_holds_ten_people_even_on_a_bigger_plan(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create());
        $this->joinAsHost($room);
        foreach (range(1, 9) as $n) {
            $this->joinAsGuest($room, 'Guest '.$n);
        }

        $this->join($room, 'Guest 10')->assertStatus(409)->assertJsonPath('message', 'This meeting is full (10 people on the host’s plan). Try again in a little while.');
        $this->assertSame(10, MeetRooms::presentCount((int) $room->id));
    }

    public function test_a_session_opens_with_the_free_plans_end_and_closes_when_everyone_leaves(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $session = MeetSession::where('roomId', $room->id)->sole();
        $this->assertNull($session->endedAt);
        $this->assertSame(90 * 60, (int) $session->startedAt->diffInSeconds($session->endsAt));
        $this->assertSame(2, (int) $session->peakPeople);
        $this->assertSame($session->id, (int) $room->fresh()->sessionId);

        $this->travel(30)->seconds();
        $this->poll($host)->assertOk();
        $this->poll($ana)->assertOk();
        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($ana))->assertOk()->assertJsonPath('data.status', 'left');
        $this->assertNull($session->fresh()->endedAt);

        // the page closing sends the raw JSON beacon
        $this->call('POST', route('meet-api.leave'), [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['peer' => $host['peerId'], 'secret' => $host['secret']]))
            ->assertOk()->assertJsonPath('data.status', 'left');

        $session->refresh();
        $this->assertNotNull($session->endedAt);
        $this->assertSame('empty', $session->endReason);
        $this->assertSame(50, (int) $session->attendeeSeconds);
        $this->assertSame('idle', $room->fresh()->status);
        $this->assertTrue(MeetMessage::where('roomId', $room->id)->where('body', 'Ana left')->exists());
    }

    public function test_a_paid_plans_session_runs_to_its_own_limit(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create());
        $this->joinAsHost($room);

        $session = MeetSession::where('roomId', $room->id)->sole();
        $this->assertSame((int) config('plans.plans.pro.maxMeetingMinutes') * 60, (int) $session->startedAt->diffInSeconds($session->endsAt));
    }

    public function test_coming_back_after_a_reload_keeps_the_same_session(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $ana = $this->joinAsGuest($room, 'Ana');
        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($ana))->assertOk();
        $first = MeetSession::where('roomId', $room->id)->sole();
        $this->assertSame('empty', $first->endReason);

        $this->travel(20)->seconds();
        $again = $this->joinAsGuest($room, 'Ana', ['rejoin' => ['peerId' => $ana['peerId'], 'secret' => $ana['secret']]]);

        $this->assertSame($ana['peerId'], $again['peerId']);
        $this->assertSame(1, MeetSession::where('roomId', $room->id)->count());
        $this->assertNull($first->fresh()->endedAt);
    }

    public function test_attendee_seconds_advance_with_each_poll_up_to_the_gone_gap(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $ana = $this->joinAsGuest($room, 'Ana');
        $row = fn () => MeetParticipant::where('peerId', $ana['peerId'])->first();

        $this->travel(10)->seconds();
        $this->poll($ana)->assertOk();
        $this->assertSame(10, (int) $row()->seconds);

        $this->travel(3)->seconds();
        $this->poll($ana)->assertOk();
        $this->assertSame(13, (int) $row()->seconds);

        // a long silence (a sleeping laptop) counts at most the gap after which someone is gone
        $this->travel(10)->minutes();
        $this->poll($ana)->assertOk();
        $this->assertSame(13 + MeetParticipant::GONE_AFTER, (int) $row()->seconds);
    }

    public function test_the_last_five_minutes_count_down_and_a_free_meeting_ends_at_45_minutes(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->travel(30)->minutes();
        $this->poll($host)->assertOk()->assertJsonPath('data.limit', null);

        $this->travel(56)->minutes();
        $limit = $this->poll($ana)->assertOk()->json('data.limit');
        $this->assertSame('time', $limit['reason']);
        $this->assertSame(240, $limit['left']);
        $this->assertSame('Free meetings last 1 hour 30 minutes: this one ends soon.', $limit['message']);

        $this->travel(4)->minutes();
        $this->travel(1)->seconds();
        $this->poll($ana)->assertOk()
            ->assertJsonPath('data.status', 'ended')
            ->assertJsonPath('data.message', 'Free meetings last 1 hour 30 minutes — upgrade for longer.');
        $this->poll($host)->assertOk()->assertJsonPath('data.status', 'ended');

        $session = MeetSession::where('roomId', $room->id)->sole();
        $this->assertSame('time', $session->endReason);
        $this->assertSame('ended', $room->fresh()->status);
        $this->assertSame(0, MeetRooms::presentCount((int) $room->id));

        // a new join starts a new session with a fresh clock
        $this->joinAsHost($room);
        $this->assertSame(2, MeetSession::where('roomId', $room->id)->count());
    }

    public function test_the_host_ends_the_meeting_for_everyone(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->hostAction($host, ['action' => 'end'])->assertOk()->assertJsonPath('data.ended', 2);

        $this->poll($ana)->assertOk()->assertJsonPath('data.status', 'ended')->assertJsonMissingPath('data.message');
        $this->assertSame('host', MeetSession::where('roomId', $room->id)->sole()->endReason);
    }

    public function test_chat_and_signals_reach_the_others(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $ana = $this->joinAsGuest($room, 'Ana');
        $ben = $this->joinAsGuest($room, 'Ben');

        $this->postJson(route('meet-api.chat'), ['body' => 'Hello, Ben!'], $this->peerHeaders($ana))->assertOk();
        $this->postJson(route('meet-api.signal'), ['signals' => [
            ['to' => $ben['peerId'], 'kind' => 'sdp', 'data' => ['type' => 'offer', 'sdp' => 'v=0']],
        ]], $this->peerHeaders($ana))->assertOk();

        $data = $this->poll($ben)->assertOk()->json('data');
        $this->assertContains('Hello, Ben!', array_column($data['chat'], 'body'));
        $this->assertCount(1, $data['signals']);
        $this->assertSame($ana['peerId'], $data['signals'][0]['from']);
        $this->assertSame('offer', $data['signals'][0]['data']['type']);

        // not echoed back to the sender
        $this->assertSame([], $this->poll($ana)->json('data.signals'));
    }

    public function test_the_ice_servers_carry_turn_only_for_people_in_a_meeting(): void
    {
        config(['meetly.turn.key_id' => null, 'meetly.turn.api_token' => null]);
        $room = $this->meetRoom(User::factory()->create());
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->getJson(route('meet-api.ice'))->assertOk()->assertJsonPath('data.iceServers.0.urls.0', 'stun:stun.cloudflare.com:3478');
        $this->getJson(route('meet-api.ice'), $this->peerHeaders($ana))->assertOk()->assertJsonStructure(['data' => ['iceServers', 'ttl']]);
    }
}
