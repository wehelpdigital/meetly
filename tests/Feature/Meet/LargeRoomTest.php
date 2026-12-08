<?php

namespace Tests\Feature\Meet;

use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Rooms while they run on LiveKit (moved there by the dynamic engine:
 * EngineSwitchTest): the access token's claims (only the host is roomAdmin),
 * tokens only for people in a room on LiveKit now, and ending the meeting or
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

    /**
     * A credit room with its host in, moved to LiveKit (as when an 11th person joins).
     *
     * @return array{0: MeetRoom, 1: array<string, mixed>}
     */
    private function roomOnLiveKit(): array
    {
        $room = $this->creditRoom();
        $host = $this->joinAsHost($room);
        $room->refresh();
        MeetRooms::switchEngine($room, 'livekit');

        return [$room->fresh(), $host];
    }

    public function test_the_access_tokens_carry_the_right_grants(): void
    {
        [$room, $host] = $this->roomOnLiveKit();
        $ana = $this->joinAsGuest($room, 'Ana Cruz');
        $session = MeetSession::where('roomId', $room->id)->sole();
        $name = 'meetly-'.$room->id.'-'.$session->id;

        $hostAccess = $this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($host))->assertOk()->json('data');
        $this->assertSame('wss://lk.meetly.test', $hostAccess['url']);
        $this->assertSame($name, $hostAccess['room']);
        $this->assertSame($host['peerId'], $hostAccess['identity']);
        $this->assertTrue($hostAccess['canPublish']);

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
        $this->assertTrue($guest['video']['canPublish']);
        $this->assertSame($name, $guest['video']['room']);
        $this->assertSame(['role' => 'guest'], json_decode($guest['metadata'], true));
    }

    public function test_tokens_are_only_for_people_in_a_room_on_livekit_now(): void
    {
        $standard = $this->creditRoom();
        $inStandard = $this->joinAsGuest($standard, 'Ana');
        $this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($inStandard))
            ->assertStatus(409)
            ->assertJsonPath('message', 'This meeting is on direct connections right now: there is nothing to connect to.');

        [$room, $host] = $this->roomOnLiveKit();
        $room->forceFill(['settings' => array_merge((array) $room->settings, ['lobby' => true])])->save();
        $waiting = $this->joinAsGuest($room, 'Ben');
        $this->assertSame('waiting', $waiting['status']);
        $this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($waiting))->assertForbidden();
        $this->postJson(route('meet-api.livekit-token'))->assertUnauthorized();

        $this->withoutLiveKit();
        $this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($host))
            ->assertStatus(503)
            ->assertJsonPath('message', 'Big meetings are switched off on Meetly right now.');
    }

    public function test_ending_for_everyone_deletes_the_livekit_room(): void
    {
        [$room, $host] = $this->roomOnLiveKit();
        $this->joinAsGuest($room, 'Ana');
        $name = 'meetly-'.$room->id.'-'.$room->fresh()->sessionId;

        $this->hostAction($host, ['action' => 'end'])->assertOk()->assertJsonPath('data.ended', 2);

        $this->assertSame('p2p', $room->fresh()->engine);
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
        [$room, $host] = $this->roomOnLiveKit();
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->hostAction($host, ['action' => 'remove', 'peerId' => $ana['peerId']])->assertOk();

        $this->poll($ana)->assertOk()->assertJsonPath('data.status', 'removed');
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/twirp/livekit.RoomService/RemoveParticipant')
            && $request['identity'] === $ana['peerId']);
    }

    public function test_rooms_on_direct_connections_never_call_livekit(): void
    {
        $room = $this->creditRoom();
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $this->hostAction($host, ['action' => 'remove', 'peerId' => $ana['peerId']])->assertOk();
        $this->hostAction($host, ['action' => 'end'])->assertOk();

        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'livekit'));
    }
}
