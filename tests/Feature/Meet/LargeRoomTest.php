<?php

namespace Tests\Feature\Meet;

use App\Models\MeetSession;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Large rooms (LiveKit): refused when LiveKit is not set up or the owner has
 * no large-room hours; the access token's claims (only the host is
 * roomAdmin); the host is told the hours left; ending the meeting or
 * removing someone also tells LiveKit (DeleteRoom / RemoveParticipant).
 * LiveKit's server API is faked; the keys are test values set with config().
 */
class LargeRoomTest extends TestCase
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

    public function test_a_large_room_cant_start_when_livekit_is_not_set_up(): void
    {
        $this->withoutLiveKit();
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create(), ['engine' => 'livekit']);

        $this->join($room)->assertStatus(503);
        $this->postJson(route('meet-api.join'), ['code' => $room->code, 'ticket' => MeetRooms::ticket($room, (int) $room->usersId)])->assertStatus(503);
        $this->assertSame(0, MeetSession::count());
    }

    public function test_a_large_room_cant_start_without_large_room_hours(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create(), ['engine' => 'livekit']);
        $this->spendLargeRoomMinutes($room, (int) config('plans.plans.pro.largeRoomMinutes'));

        $this->postJson(route('meet-api.join'), ['code' => $room->code, 'ticket' => MeetRooms::ticket($room, (int) $room->usersId)])
            ->assertForbidden()
            ->assertJsonPath('message', 'The host has no large-room hours left this month, so this large meeting can’t start.');
        $this->assertSame(0, MeetSession::count());
    }

    public function test_a_large_room_needs_a_plan_with_large_rooms(): void
    {
        $owner = User::factory()->onPlan('pro')->create();
        $room = $this->meetRoom($owner, ['engine' => 'livekit']);
        $owner->forceFill(['plan' => 'starter'])->save();
        MeetRooms::flush();

        $this->join($room)->assertForbidden()->assertJsonPath('message', 'This large room needs the host to be on a plan with large rooms (Pro or Business).');
    }

    public function test_a_large_room_holds_the_plans_full_number_of_people(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create(), ['engine' => 'livekit']);

        $host = $this->joinAsHost($room);

        $this->assertSame(50, $host['room']['settings']['maxPeople']);
        $this->assertSame('livekit', $host['room']['engine']);
        // no TURN credentials: media goes through LiveKit
        $this->assertCount(1, $host['ice']['iceServers']);
        foreach (range(1, 11) as $n) {
            $this->joinAsGuest($room, 'Guest '.$n);
        }
        $this->assertSame(12, MeetRooms::presentCount((int) $room->id));
    }

    public function test_the_access_tokens_carry_the_right_grants(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create(), ['engine' => 'livekit']);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana Cruz');
        $session = MeetSession::where('roomId', $room->id)->sole();
        $name = 'meetly-'.$room->id.'-'.$session->id;

        $hostAccess = $this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($host))->assertOk()->json('data');
        $this->assertSame('wss://lk.meetly.test', $hostAccess['url']);
        $this->assertSame($name, $hostAccess['room']);
        $this->assertSame($host['peerId'], $hostAccess['identity']);

        $claims = $this->jwtClaims($hostAccess['token']);
        $this->assertSame('APItestkey', $claims['iss']);
        $this->assertSame($host['peerId'], $claims['sub']);
        $this->assertSame('Host', $claims['name']);
        $this->assertLessThanOrEqual(time(), $claims['nbf']);
        $this->assertGreaterThan(time() + 3600, $claims['exp']);
        $this->assertSame(['role' => 'host'], json_decode($claims['metadata'], true));
        $this->assertSame([
            'room' => $name,
            'roomJoin' => true,
            'canPublish' => true,
            'canSubscribe' => true,
            'canPublishData' => true,
            'roomAdmin' => true,
        ], $claims['video']);

        $guest = $this->jwtClaims($this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($ana))->assertOk()->json('data.token'));
        $this->assertSame($ana['peerId'], $guest['sub']);
        $this->assertSame('Ana Cruz', $guest['name']);
        $this->assertArrayNotHasKey('roomAdmin', $guest['video']);
        $this->assertSame($name, $guest['video']['room']);
        $this->assertSame(['role' => 'guest'], json_decode($guest['metadata'], true));
    }

    public function test_tokens_are_only_for_people_in_a_live_large_room(): void
    {
        $owner = User::factory()->onPlan('pro')->create();
        $standard = $this->meetRoom($owner);
        $inStandard = $this->joinAsGuest($standard, 'Ana');
        $this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($inStandard))->assertStatus(409);

        $large = $this->meetRoom($owner, ['engine' => 'livekit', 'settings' => ['lobby' => true]]);
        $waiting = $this->joinAsGuest($large, 'Ben');
        $this->assertSame('waiting', $waiting['status']);
        $this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($waiting))->assertForbidden();
        $this->postJson(route('meet-api.livekit-token'))->assertUnauthorized();

        $host = $this->joinAsHost($large);
        $this->withoutLiveKit();
        $this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($host))->assertStatus(503);
    }

    public function test_the_host_is_told_the_hours_left_and_guests_are_not(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create(), ['engine' => 'livekit']);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $hours = $this->poll($host)->assertOk()->json('data.hours');
        $this->assertSame((int) config('plans.plans.pro.largeRoomMinutes'), $hours['left']);
        $this->assertFalse($hours['grace']);
        $this->poll($ana)->assertOk()->assertJsonPath('data.hours', null);
    }

    public function test_when_the_hours_run_out_the_meeting_ends_after_the_grace(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create(), ['engine' => 'livekit']);
        $host = $this->joinAsHost($room);
        $this->spendLargeRoomMinutes($room, (int) config('plans.plans.pro.largeRoomMinutes'));
        $this->travel(MeetSessions::HOURS_CACHE + 1)->seconds();

        $data = $this->poll($host)->assertOk()->json('data');
        $this->assertSame('hours', $data['limit']['reason']);
        $this->assertSame(MeetSessions::GRACE_MINUTES * 60, $data['limit']['left']);
        $this->assertTrue($data['hours']['grace']);

        $this->travel(MeetSessions::GRACE_MINUTES)->minutes();
        $this->travel(1)->seconds();
        $this->poll($host)->assertOk()
            ->assertJsonPath('data.status', 'ended')
            ->assertJsonPath('data.message', 'The host’s large-room hours ran out, so the meeting ended. More hours can be added under Billing.');
        $this->assertSame('hours', MeetSession::where('roomId', $room->id)->sole()->endReason);
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/twirp/livekit.RoomService/DeleteRoom'));
    }

    public function test_ending_for_everyone_deletes_the_livekit_room(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create(), ['engine' => 'livekit']);
        $host = $this->joinAsHost($room);
        $this->joinAsGuest($room, 'Ana');
        $name = 'meetly-'.$room->id.'-'.$room->fresh()->sessionId;

        $this->hostAction($host, ['action' => 'end'])->assertOk()->assertJsonPath('data.ended', 2);

        Http::assertSent(function (HttpRequest $request) use ($name) {
            if ($request->url() !== 'https://lk.meetly.test/twirp/livekit.RoomService/DeleteRoom') {
                return false;
            }
            $claims = $this->jwtClaims(substr($request->header('Authorization')[0], strlen('Bearer ')));

            return $request['room'] === $name && $claims['iss'] === 'APItestkey' && $claims['video']['roomAdmin'] === true;
        });
    }

    public function test_removing_someone_disconnects_them_from_livekit(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create(), ['engine' => 'livekit']);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->hostAction($host, ['action' => 'remove', 'peerId' => $ana['peerId']])->assertOk();

        $this->poll($ana)->assertOk()->assertJsonPath('data.status', 'removed');
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/twirp/livekit.RoomService/RemoveParticipant')
            && $request['identity'] === $ana['peerId']);
    }

    public function test_standard_rooms_never_call_livekit(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('pro')->create());
        $host = $this->joinAsHost($room);
        $this->hostAction($host, ['action' => 'end'])->assertOk();

        Http::assertNothingSent();
    }
}
