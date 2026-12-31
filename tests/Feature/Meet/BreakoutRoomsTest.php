<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMessage;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Breakout rooms (meet-breakout.js, /breakout): hosts set them up, open them
 * and close them; while they are open each person is told their room, a chat
 * message written in a room stays in it (a host can write to every room), and
 * guests pick a room, go back or ask for help only as the host allows.
 * Meetings only: a webinar has none.
 */
class BreakoutRoomsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
        $this->freezeSecond();
    }

    /**
     * @param  array<string, mixed>  $who  a join answer
     * @param  array<string, mixed>  $body
     */
    private function breakout(array $who, string $action, array $body = []): TestResponse
    {
        return $this->postJson(route('meet-api.breakout'), ['action' => $action] + $body, $this->peerHeaders($who));
    }

    /**
     * @param  array<string, mixed>  $who
     * @return array<string, mixed>|null
     */
    private function seenBy(array $who): ?array
    {
        return $this->poll($who)->assertOk()->json('data.room.breakout');
    }

    /**
     * @param  array<string, mixed>  $who
     * @return list<string>
     */
    private function chatSeenBy(array $who): array
    {
        return array_column($this->poll($who)->assertOk()->json('data.chat'), 'body');
    }

    public function test_hosts_set_up_and_open_the_rooms_and_each_guest_is_told_their_room(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $ben = $this->joinAsGuest($room, 'Ben');

        $this->breakout($host, 'save', ['breakout' => [
            'rooms' => ['Sales', ''],
            'assign' => [$ana['peerId'] => 'r1', $ben['peerId'] => 'r2', 'someone-else' => 'r9'],
            'minutes' => 15,
            'countdown' => 30,
        ]])->assertOk()
            ->assertJsonPath('data.breakout.state', 'draft')
            ->assertJsonPath('data.breakout.rooms', [['id' => 'r1', 'name' => 'Sales'], ['id' => 'r2', 'name' => 'Room 2']])
            ->assertJsonPath('data.breakout.assign', [$ana['peerId'] => 'r1', $ben['peerId'] => 'r2']);
        $this->assertNull($this->seenBy($ana), 'Guests see nothing of a draft.');

        $this->breakout($host, 'open')->assertOk()->assertJsonPath('data.breakout.state', 'open');

        $seen = $this->seenBy($ana);
        $this->assertSame('open', $seen['state']);
        $this->assertSame('r1', $seen['assign'][$ana['peerId']]);
        $this->assertSame(now()->getTimestampMs() + 15 * 60000, $seen['endsAt']);
        $this->assertArrayNotHasKey('help', $seen, 'Only hosts see who asked for help.');
        $this->assertContains('Breakout rooms are open', $this->chatSeenBy($host));
    }

    public function test_only_hosts_run_the_rooms(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        foreach (['save', 'open', 'close', 'move', 'broadcast', 'discard'] as $action) {
            $this->breakout($ana, $action)->assertForbidden();
        }
        $this->breakout($host, 'save', ['breakout' => ['rooms' => ['A', 'B']]])->assertOk();
        $this->breakout($ana, 'open')->assertForbidden();
        $this->assertNull($this->seenBy($ana));
    }

    public function test_a_message_written_in_a_room_stays_in_it_and_a_host_can_write_to_every_room(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $ben = $this->joinAsGuest($room, 'Ben');
        $cora = $this->joinAsGuest($room, 'Cora');
        $this->breakout($host, 'save', ['breakout' => ['rooms' => ['A', 'B'], 'assign' => [$ana['peerId'] => 'r1', $cora['peerId'] => 'r1', $ben['peerId'] => 'r2']]])->assertOk();
        $this->breakout($host, 'open')->assertOk();

        $this->postJson(route('meet-api.chat'), ['body' => 'Room A talk'], $this->peerHeaders($ana))->assertOk();
        $this->postJson(route('meet-api.chat'), ['body' => 'Main room talk'], $this->peerHeaders($host))->assertOk();
        $this->breakout($host, 'broadcast', ['body' => 'Five minutes left'])->assertOk();

        $this->assertSame('r1', MeetMessage::where('body', 'Room A talk')->value('grp'));
        $this->assertContains('Room A talk', $this->chatSeenBy($cora));
        $this->assertNotContains('Room A talk', $this->chatSeenBy($ben), 'Another room never gets it.');
        $this->assertNotContains('Room A talk', $this->chatSeenBy($host), 'Nor does the main room.');
        $this->assertNotContains('Main room talk', $this->chatSeenBy($ana));
        foreach ([$ana, $ben, $host] as $who) {
            $this->assertContains('Five minutes left', $this->chatSeenBy($who));
        }
        $this->assertSame('broadcast', MeetMessage::where('body', 'Five minutes left')->value('kind'));
    }

    public function test_closing_gives_people_the_countdown_then_brings_everyone_back(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $this->breakout($host, 'save', ['breakout' => ['rooms' => ['A'], 'assign' => [$ana['peerId'] => 'r1'], 'countdown' => 30]])->assertOk();
        $this->breakout($host, 'open')->assertOk();
        $this->breakout($host, 'save', ['breakout' => ['rooms' => ['B']]])->assertStatus(409);

        $this->breakout($host, 'close')->assertOk()
            ->assertJsonPath('data.breakout.state', 'closing')
            ->assertJsonPath('data.breakout.closesAt', now()->getTimestampMs() + 30000);
        $this->assertSame('closing', $this->seenBy($ana)['state']);

        $this->travel(31)->seconds();
        $this->assertNull($this->seenBy($ana), 'Everyone is back in the main room.');
        // the same rooms and people, ready to open again
        $this->assertSame(['draft', 'r1'], [$this->seenBy($host)['state'], $this->seenBy($host)['assign'][$ana['peerId']]]);
    }

    public function test_rooms_close_by_themselves_when_their_time_is_up(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $this->breakout($host, 'save', ['breakout' => ['rooms' => ['A'], 'assign' => [$ana['peerId'] => 'r1'], 'minutes' => 5, 'countdown' => 0]])->assertOk();
        $this->breakout($host, 'open')->assertOk();

        $this->travel(4)->minutes();
        $this->assertSame('open', $this->seenBy($ana)['state']);
        $this->travel(61)->seconds();
        $this->assertNull($this->seenBy($ana));
    }

    public function test_guests_pick_a_room_and_go_back_only_when_the_host_allows_it(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $this->breakout($host, 'save', ['breakout' => ['rooms' => ['A', 'B'], 'assign' => [$ana['peerId'] => 'r1'], 'choose' => false, 'back' => false]])->assertOk();
        $this->breakout($host, 'open')->assertOk();

        $this->breakout($ana, 'pick', ['room' => 'r2'])->assertForbidden();
        $this->breakout($ana, 'back')->assertForbidden();
        $this->assertSame('r1', $this->seenBy($ana)['assign'][$ana['peerId']]);

        $this->breakout($host, 'close')->assertOk();
        $this->breakout($host, 'close')->assertOk(); // closing ones close at once
        $this->breakout($host, 'save', ['breakout' => ['rooms' => ['A', 'B'], 'choose' => true, 'back' => true]])->assertOk();
        $this->breakout($host, 'open')->assertOk();

        $this->breakout($ana, 'pick', ['room' => 'r9'])->assertNotFound();
        $this->breakout($ana, 'pick', ['room' => 'r2'])->assertOk()->assertJsonPath('data.breakout.assign.'.$ana['peerId'], 'r2');
        $this->breakout($ana, 'back')->assertOk();
        $this->assertArrayNotHasKey($ana['peerId'], $this->seenBy($ana)['assign']);
    }

    public function test_a_guest_in_a_room_asks_the_hosts_for_help(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $ben = $this->joinAsGuest($room, 'Ben');
        $this->breakout($host, 'save', ['breakout' => ['rooms' => ['A'], 'assign' => [$ana['peerId'] => 'r1']]])->assertOk();
        $this->breakout($host, 'open')->assertOk();

        $this->breakout($ben, 'help')->assertStatus(409);
        $this->breakout($ana, 'help')->assertOk()->assertJsonPath('message', 'The hosts were asked to come to your room.');

        $help = $this->seenBy($host)['help'];
        $this->assertSame([[$ana['peerId'], 'Ana', 'r1']], array_map(fn (array $h) => [$h['peerId'], $h['name'], $h['room']], $help));

        // a host who comes to the room answers it
        $this->breakout($host, 'move', ['peerId' => $host['peerId'], 'room' => 'r1'])->assertOk();
        $this->breakout($host, 'helped', ['peerId' => $ana['peerId']])->assertOk()->assertJsonPath('data.breakout.help', []);
    }

    public function test_a_host_moves_only_people_in_the_meeting_to_real_rooms(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $other = $this->joinAsGuest($this->meetRoom(User::factory()->create()), 'Elsewhere');
        $this->breakout($host, 'save', ['breakout' => ['rooms' => ['A']]])->assertOk();

        $this->breakout($host, 'move', ['peerId' => $other['peerId'], 'room' => 'r1'])->assertNotFound();
        $this->breakout($host, 'move', ['peerId' => $ana['peerId'], 'room' => 'r5'])->assertNotFound();
        $this->breakout($host, 'move', ['peerId' => $ana['peerId'], 'room' => 'r1'])->assertOk()
            ->assertJsonPath('data.breakout.assign.'.$ana['peerId'], 'r1');
    }

    public function test_a_webinar_has_no_breakout_rooms(): void
    {
        $room = $this->webinarRoom();
        $host = $this->joinAsHost($room);

        $this->breakout($host, 'save', ['breakout' => ['rooms' => ['A']]])->assertForbidden();
        $this->assertNull($this->poll($host)->json('data.room.breakout'));
    }
}
