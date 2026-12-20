<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A webinar's stage: guests join the audience and may not talk; a raised
 * hand, the host's invitation, accepting or declining, and going back to the
 * audience (POST stage, checked on the server); 10 people on the stage at
 * most, hosts included, with a line for the next ones that moves by itself
 * (and lets raised hands up without a host when the owner wants that). No
 * part of a webinar runs on LiveKit.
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

    /**
     * The line for the stage as the host's page gets it.
     *
     * @param  array<string, mixed>  $host
     * @return array<string, string> name => stage
     */
    private function line(array $host): array
    {
        return collect($this->poll($host)->assertOk()->json('data.audience.queue'))->pluck('stage', 'name')->all();
    }

    private function stageOf(array $joined): ?string
    {
        return MeetParticipant::where('peerId', $joined['peerId'])->value('stage');
    }

    /**
     * $count guests brought up by the host, all on the stage.
     *
     * @param  array<string, mixed>  $host
     * @return list<array<string, mixed>>
     */
    private function bringUp(MeetRoom $room, array $host, int $count): array
    {
        $guests = $this->fillWithGuests($room, $count);
        foreach ($guests as $guest) {
            $this->stage($host, ['action' => 'invite', 'peerId' => $guest['peerId']])->assertOk()->assertJsonPath('data.place', 'invited');
            $this->stage($guest, ['action' => 'accept'])->assertOk();
        }

        return $guests;
    }

    public function test_guests_join_the_audience_and_hosts_can_talk(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->assertSame(['stage' => 'host', 'hand' => null, 'canPublish' => true], $host['stage']);
        $this->assertSame(['stage' => 'audience', 'hand' => null, 'canPublish' => false], $ana['stage']);
        $this->assertSame('webinar', $ana['room']['mode']);

        $this->assertSame('watch', $ana['room']['engine']);
        $this->assertNull($ana['scene'], 'The audience sees the stage in the broadcast.');

        // the stage's people list leaves the audience out; hosts get their names on request
        $seen = $this->poll($host, ['audience' => true])->assertOk()->assertJsonCount(1, 'data.participants');
        $this->assertSame(1, $seen->json('data.audience.count'));
        $this->assertSame(['Ana'], array_column($seen->json('data.audience.list'), 'name'));
        $this->poll($host)->assertOk()->assertJsonMissingPath('data.audience.list');
        $this->poll($ana)->assertOk()->assertJsonPath('data.stage.canPublish', false)->assertJsonMissingPath('data.participants');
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
        $this->stage($ana, ['action' => 'accept'])->assertStatus(409)
            ->assertJsonPath('message', 'Nobody invited you to the stage (or the invite was taken back).');
        $this->stage($ana, ['action' => 'dance'])->assertStatus(422);

        $this->assertSame('audience', $this->stageOf($ana));
    }

    public function test_a_raised_hand_an_invitation_and_back_to_the_audience(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $hand = $this->stage($ana, ['action' => 'hand'])->assertOk()->json('data.stage');
        $this->assertSame('audience', $hand['stage']);
        $this->assertSame(now()->getTimestampMs(), $hand['hand']);
        $this->poll($host)->assertOk()->assertJsonPath('data.audience.queue.0', [
            'peerId' => $ana['peerId'], 'name' => 'Ana', 'headline' => null, 'stage' => 'audience', 'hand' => now()->getTimestampMs(),
        ]);

        $this->stage($host, ['action' => 'invite', 'peerId' => $ana['peerId']])->assertOk();
        $this->poll($ana)->assertOk()->assertJsonPath('data.stage.stage', 'invited')->assertJsonPath('data.stage.canPublish', false);

        $this->stage($ana, ['action' => 'accept'])->assertOk()
            ->assertJsonPath('data.stage', ['stage' => 'on', 'hand' => null, 'canPublish' => true]);
        $seen = $this->personSeenBy($host, $ana['peerId']);
        $this->assertTrue($seen['speaker']);
        $this->assertTrue($seen['viaHand'], 'They came up by raising a hand.');
        $this->assertSame([], $this->line($host));
        $this->assertTrue(MeetMessage::where('roomId', $room->id)->where('body', 'Ana joined the stage')->exists());

        $this->stage($host, ['action' => 'back', 'peerId' => $ana['peerId']])->assertOk();
        $this->poll($ana)->assertOk()->assertJsonPath('data.stage', ['stage' => 'audience', 'hand' => null, 'canPublish' => false]);
        $this->assertTrue(MeetMessage::where('roomId', $room->id)->where('body', 'Ana went back to the audience')->exists());
        Http::assertNothingSent();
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

    public function test_the_stage_holds_ten_hosts_included_and_the_next_one_gets_the_first_free_seat(): void
    {
        $room = $this->creditRoom(attributes: ['mode' => 'webinar']);
        $host = $this->joinAsHost($room);
        $speakers = $this->bringUp($room, $host, 9);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->stage($host, ['action' => 'invite', 'peerId' => $ana['peerId']])->assertOk()->assertJsonPath('data.place', 'next');
        $this->assertSame(['Ana' => 'next'], $this->line($host), 'Nobody stepped down yet.');
        $this->stage($ana, ['action' => 'accept'])->assertStatus(409);

        $this->stage($speakers[0], ['action' => 'leave'])->assertOk();
        $this->assertSame('invited', $this->stageOf($ana), 'The free seat is theirs at once.');
        $this->stage($ana, ['action' => 'accept'])->assertOk()->assertJsonPath('data.stage.canPublish', true);
    }

    public function test_the_owners_seat_is_kept_while_they_are_away(): void
    {
        $room = $this->creditRoom(attributes: ['mode' => 'webinar']);
        $host = $this->joinAsHost($room);
        $cohost = $this->joinAsGuest($room, 'Cora');
        $this->hostAction($host, ['action' => 'cohost', 'peerId' => $cohost['peerId']])->assertOk();
        $this->bringUp($room, $host, 8);
        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($host))->assertOk();
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->stage($cohost, ['action' => 'invite', 'peerId' => $ana['peerId']])->assertOk()->assertJsonPath('data.place', 'next');
    }

    public function test_no_co_host_is_added_to_a_full_stage(): void
    {
        $room = $this->creditRoom(attributes: ['mode' => 'webinar']);
        $host = $this->joinAsHost($room);
        $speakers = $this->bringUp($room, $host, 9);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->hostAction($host, ['action' => 'cohost', 'peerId' => $ana['peerId']])->assertStatus(409);
        $this->assertSame('guest', MeetParticipant::where('peerId', $ana['peerId'])->value('role'));
        // someone who is on the stage already has their seat
        $this->hostAction($host, ['action' => 'cohost', 'peerId' => $speakers[0]['peerId']])->assertOk();
    }

    public function test_an_invite_nobody_answers_goes_to_the_next_in_line_only_when_someone_waits(): void
    {
        $room = $this->creditRoom(attributes: ['mode' => 'webinar']);
        $host = $this->joinAsHost($room);
        $speakers = $this->bringUp($room, $host, 8);
        $ana = $this->joinAsGuest($room, 'Ana');
        $ben = $this->joinAsGuest($room, 'Ben');
        $this->stage($host, ['action' => 'invite', 'peerId' => $ana['peerId']])->assertOk()->assertJsonPath('data.place', 'invited');

        $this->travel(20)->seconds();
        collect($speakers)->each(fn (array $speaker) => $this->poll($speaker)->assertOk());
        $this->poll($host)->assertOk();
        $this->travel(20)->seconds();
        collect($speakers)->each(fn (array $speaker) => $this->poll($speaker)->assertOk());
        $this->poll($host)->assertOk();
        $this->travel(20)->seconds();
        $this->assertSame(['Ana' => 'invited'], $this->line($host), 'Nobody else waits: Ana may take her time.');

        $this->stage($host, ['action' => 'invite', 'peerId' => $ben['peerId']])->assertOk()->assertJsonPath('data.place', 'invited');
        $this->assertSame(['Ben' => 'invited'], $this->line($host));
        $this->assertSame('audience', $this->stageOf($ana));
    }

    public function test_with_auto_stage_raised_hands_come_up_in_order_without_a_host(): void
    {
        $room = $this->creditRoom(attributes: ['mode' => 'webinar']);
        $host = $this->joinAsHost($room);
        $speakers = $this->bringUp($room, $host, 8);
        [$ana, $ben] = [$this->joinAsGuest($room, 'Ana'), $this->joinAsGuest($room, 'Ben')];

        $this->stage($ben, ['action' => 'hand'])->assertOk();
        $this->travel(2)->seconds();
        $this->stage($ana, ['action' => 'hand'])->assertOk();
        $this->assertSame(['Ben' => 'audience', 'Ana' => 'audience'], $this->line($host), 'Off: the host decides.');

        $this->hostAction($host, ['action' => 'settings', 'settings' => ['autoStage' => true]])->assertOk();
        $this->assertSame(['Ben' => 'invited', 'Ana' => 'audience'], $this->line($host), 'One seat is free: the first hand gets it.');

        $this->stage($speakers[0], ['action' => 'leave'])->assertOk();
        $this->assertSame('invited', $this->stageOf($ana));
    }

    public function test_a_reload_keeps_the_place_on_the_stage_for_a_minute(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        [$ana] = $this->bringUp($room, $host, 1);
        $rejoin = ['rejoin' => ['peerId' => $ana['peerId'], 'secret' => $ana['secret']]];

        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($ana))->assertOk();
        $this->travel(20)->seconds();
        $this->poll($host)->assertOk();
        $this->join($room, 'Ana', $rejoin)->assertOk()->assertJsonPath('data.stage.stage', 'on');

        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($ana))->assertOk();
        foreach ([20, 40, 60] as $seconds) {
            $this->travel(20)->seconds();
            $this->poll($host)->assertOk();
        }
        $this->travel(5)->seconds();
        $this->join($room, 'Ana', $rejoin)->assertOk()->assertJsonPath('data.stage.stage', 'audience')->assertJsonPath('data.room.engine', 'watch');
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

    public function test_nobody_in_a_webinar_gets_a_livekit_token(): void
    {
        $room = $this->creditRoom(attributes: ['mode' => 'webinar']);
        $host = $this->joinAsHost($room);
        $this->fillWithGuests($room, 11);
        $this->poll($host)->assertOk()->assertJsonPath('data.room.engine', 'p2p');

        $this->postJson(route('meet-api.livekit-token'), [], $this->peerHeaders($host))->assertStatus(409);
        Http::assertNothingSent();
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
