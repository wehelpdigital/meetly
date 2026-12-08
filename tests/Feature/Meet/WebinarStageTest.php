<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Webinars: guests join the audience and may not publish; a raised hand,
 * the host's invitation, accepting or declining, and going back to the
 * audience (POST stage, checked on the server); at most 6 on stage besides
 * the hosts; the open floor; and on LiveKit the audience's token cannot
 * publish and every change updates the person's permission (UpdateParticipant).
 */
class WebinarStageTest extends TestCase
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

    private function webinar(): MeetRoom
    {
        return $this->meetRoom(User::factory()->onPlan('starter')->create(), ['mode' => 'webinar']);
    }

    /**
     * @param  array<string, mixed>  $joined
     * @param  array<string, mixed>  $body  {action, peerId?, on?}
     */
    private function stage(array $joined, array $body): TestResponse
    {
        return $this->postJson(route('meet-api.stage'), $body, $this->peerHeaders($joined));
    }

    /**
     * Someone's row in a poll's people list.
     *
     * @param  array<string, mixed>  $poller
     * @return array<string, mixed>
     */
    private function personSeenBy(array $poller, string $peerId): array
    {
        return collect($this->poll($poller)->assertOk()->json('data.participants'))->firstWhere('peerId', $peerId);
    }

    private function permissionSent(string $peerId, bool $canPublish): bool
    {
        return Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/twirp/livekit.RoomService/UpdateParticipant')
            && $request['identity'] === $peerId
            && $request['permission']['canPublish'] === $canPublish
            && $request['permission']['canSubscribe'] === true)->isNotEmpty();
    }

    public function test_guests_join_the_audience_and_hosts_can_talk(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->assertSame(['stage' => 'host', 'hand' => null, 'canPublish' => true], $host['stage']);
        $this->assertSame(['stage' => 'audience', 'hand' => null, 'canPublish' => false], $ana['stage']);
        $this->assertSame('webinar', $ana['room']['mode']);

        $seen = $this->personSeenBy($host, $ana['peerId']);
        $this->assertSame('audience', $seen['stage']);
        $this->assertFalse($seen['speaker']);
        $this->assertTrue($this->personSeenBy($ana, $host['peerId'])['speaker']);
        $this->poll($ana)->assertOk()->assertJsonPath('data.stage.canPublish', false);
    }

    public function test_the_audience_cant_take_the_stage_or_run_it(): void
    {
        $room = $this->webinar();
        $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $ben = $this->joinAsGuest($room, 'Ben');

        $this->stage($ana, ['action' => 'invite', 'peerId' => $ana['peerId']])->assertForbidden();
        $this->stage($ana, ['action' => 'back', 'peerId' => $ben['peerId']])->assertForbidden();
        $this->stage($ana, ['action' => 'lowerHand', 'peerId' => $ben['peerId']])->assertForbidden();
        $this->stage($ana, ['action' => 'openFloor', 'on' => true])->assertForbidden();
        $this->stage($ana, ['action' => 'accept'])->assertStatus(409)
            ->assertJsonPath('message', 'Nobody invited you to the stage (or the invite was taken back).');
        $this->stage($ana, ['action' => 'dance'])->assertStatus(422);

        $this->assertSame('audience', MeetParticipant::where('peerId', $ana['peerId'])->value('stage'));
        $this->assertFalse((bool) $room->fresh()->settingsArray()['openFloor']);
    }

    public function test_a_raised_hand_an_invitation_and_back_to_the_audience(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $hand = $this->stage($ana, ['action' => 'hand'])->assertOk()->json('data.stage');
        $this->assertSame('audience', $hand['stage']);
        $this->assertSame(now()->getTimestampMs(), $hand['hand']);
        $this->assertSame(now()->getTimestampMs(), $this->personSeenBy($host, $ana['peerId'])['hand']);

        $this->stage($host, ['action' => 'invite', 'peerId' => $ana['peerId']])->assertOk();
        $this->poll($ana)->assertOk()->assertJsonPath('data.stage.stage', 'invited')->assertJsonPath('data.stage.canPublish', false);

        $this->stage($ana, ['action' => 'accept'])->assertOk()
            ->assertJsonPath('data.stage', ['stage' => 'on', 'hand' => null, 'canPublish' => true]);
        $this->assertTrue($this->personSeenBy($host, $ana['peerId'])['speaker']);
        $this->assertTrue(MeetMessage::where('roomId', $room->id)->where('body', 'Ana joined the stage')->exists());

        $this->stage($host, ['action' => 'back', 'peerId' => $ana['peerId']])->assertOk();
        $this->poll($ana)->assertOk()->assertJsonPath('data.stage', ['stage' => 'audience', 'hand' => null, 'canPublish' => false]);
        $this->assertTrue(MeetMessage::where('roomId', $room->id)->where('body', 'Ana went back to the audience')->exists());
        // p2p: the browsers enforce it, nothing to tell LiveKit
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'livekit'));
    }

    public function test_declining_leaving_and_lowering_hands(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->stage($host, ['action' => 'invite', 'peerId' => $ana['peerId']])->assertOk();
        $this->stage($ana, ['action' => 'decline'])->assertOk()->assertJsonPath('data.stage.stage', 'audience');

        $this->stage($host, ['action' => 'invite', 'peerId' => $ana['peerId']])->assertOk();
        $this->stage($ana, ['action' => 'accept'])->assertOk();
        $this->stage($ana, ['action' => 'leave'])->assertOk()->assertJsonPath('data.stage.stage', 'audience');

        $this->stage($ana, ['action' => 'hand'])->assertOk();
        $this->stage($host, ['action' => 'lowerHand', 'peerId' => $ana['peerId']])->assertOk();
        $this->assertNull(MeetParticipant::where('peerId', $ana['peerId'])->value('handAt'));

        $this->stage($host, ['action' => 'invite', 'peerId' => $host['peerId']])->assertStatus(409);
        $this->stage($host, ['action' => 'leave'])->assertStatus(409)->assertJsonPath('message', 'Hosts and co-hosts are always on the stage.');
    }

    public function test_the_stage_holds_six_besides_the_hosts(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $guests = $this->fillWithGuests($room, 7);

        foreach (array_slice($guests, 0, 6) as $guest) {
            $this->stage($host, ['action' => 'invite', 'peerId' => $guest['peerId']])->assertOk();
        }
        $this->stage($host, ['action' => 'invite', 'peerId' => $guests[6]['peerId']])->assertStatus(409)
            ->assertJsonPath('message', 'The stage is full (6 people besides the hosts). Send someone back to the audience first.');

        $this->stage($host, ['action' => 'back', 'peerId' => $guests[0]['peerId']])->assertOk();
        $this->stage($host, ['action' => 'invite', 'peerId' => $guests[6]['peerId']])->assertOk();
    }

    public function test_the_open_floor_lets_everyone_talk(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->stage($host, ['action' => 'openFloor', 'on' => true])->assertOk()->assertJsonPath('data.room.settings.openFloor', true);
        $this->poll($ana)->assertOk()->assertJsonPath('data.stage.canPublish', true);
        $this->stage($ana, ['action' => 'hand'])->assertStatus(409);

        $this->stage($host, ['action' => 'openFloor', 'on' => false])->assertOk();
        $this->poll($ana)->assertOk()->assertJsonPath('data.stage.canPublish', false);
        $this->stage($host, ['action' => 'openFloor'])->assertStatus(422);
    }

    public function test_meetings_have_no_stage(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->assertSame(['stage' => null, 'hand' => null, 'canPublish' => true], $ana['stage']);
        $this->stage($host, ['action' => 'invite', 'peerId' => $ana['peerId']])->assertStatus(409)
            ->assertJsonPath('message', 'This meeting has no stage: everyone can talk.');
    }

    public function test_on_livekit_the_audience_cant_publish_until_it_is_on_stage(): void
    {
        $room = $this->creditRoom(attributes: ['mode' => 'webinar']);
        $host = $this->joinAsHost($room);
        $room->refresh();
        MeetRooms::switchEngine($room, 'livekit');
        $ana = $this->joinAsGuest($room, 'Ana');
        $ben = $this->joinAsGuest($room, 'Ben');

        $access = $this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($ana))->assertOk()->json('data');
        $this->assertFalse($access['canPublish']);
        $this->assertFalse($this->jwtClaims($access['token'])['video']['canPublish']);
        $this->assertTrue($this->jwtClaims($this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($host))->json('data.token'))['video']['canPublish']);

        $this->stage($host, ['action' => 'invite', 'peerId' => $ana['peerId']])->assertOk();
        $this->assertFalse($this->permissionSent($ana['peerId'], true), 'An invitation alone changes nothing.');
        $this->stage($ana, ['action' => 'accept'])->assertOk();
        $this->assertTrue($this->permissionSent($ana['peerId'], true));
        $this->assertTrue($this->jwtClaims($this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($ana))->json('data.token'))['video']['canPublish']);

        $this->stage($host, ['action' => 'back', 'peerId' => $ana['peerId']])->assertOk();
        $this->assertTrue($this->permissionSent($ana['peerId'], false));

        $this->stage($host, ['action' => 'openFloor', 'on' => true])->assertOk();
        $this->assertTrue($this->permissionSent($ben['peerId'], true));

        $this->stage($host, ['action' => 'openFloor', 'on' => false])->assertOk();
        $this->hostAction($host, ['action' => 'cohost', 'peerId' => $ben['peerId']])->assertOk();
        $this->assertTrue($this->permissionSent($ben['peerId'], true));
        $this->poll($ben)->assertOk()->assertJsonPath('data.stage.stage', 'host');
    }

    public function test_a_co_host_who_steps_down_goes_back_to_the_audience(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->hostAction($host, ['action' => 'cohost', 'peerId' => $ana['peerId']])->assertOk();
        $this->poll($ana)->assertOk()->assertJsonPath('data.stage.canPublish', true);

        $this->hostAction($host, ['action' => 'uncohost', 'peerId' => $ana['peerId']])->assertOk();
        $this->poll($ana)->assertOk()->assertJsonPath('data.stage', ['stage' => 'audience', 'hand' => null, 'canPublish' => false]);
    }
}
