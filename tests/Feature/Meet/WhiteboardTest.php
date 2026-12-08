<?php

namespace Tests\Feature\Meet;

use App\Models\MeetBoardOp;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The whiteboard (POST /api/meet/v1/board, MeetCollabController): putting it
 * on the stage, who may draw, strokes kept for latecomers and sent by the
 * poll only to pages that ask (wb), undo of one's own line, clear by hosts,
 * and meet:prune taking it off the stage of an empty room.
 */
class WhiteboardTest extends TestCase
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

    private function room(array $attributes = []): MeetRoom
    {
        return $this->meetRoom(User::factory()->onPlan('starter')->create(), $attributes);
    }

    /**
     * @param  array<string, mixed>  $joined
     * @param  array<string, mixed>  $body
     */
    private function board(array $joined, array $body): TestResponse
    {
        return $this->postJson(route('meet-api.board'), $body, $this->peerHeaders($joined));
    }

    /** @return array<string, mixed> a stroke op body */
    private function stroke(string $uid, string $g = 'g1', array $data = []): array
    {
        return ['op' => 'stroke', 'uid' => $uid, 'g' => $g, 'data' => array_merge(['c' => '#2563EB', 'w' => 0.0045, 't' => 'pen', 'p' => [100, 200, 300, 400, 500, 600]], $data)];
    }

    public function test_the_host_puts_the_board_on_the_stage_and_every_poll_says_so(): void
    {
        $room = $this->room();
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room);

        $this->poll($guest)->assertOk()->assertJsonPath('data.room.board.on', false);
        $this->board($host, ['op' => 'show'])->assertOk()->assertJsonPath('data.board.on', true);

        $this->assertTrue((bool) $room->fresh()->boardOn);
        $this->poll($guest)->assertOk()->assertJsonPath('data.room.board.on', true)->assertJsonPath('data.room.board.last', 0);

        $this->board($host, ['op' => 'hide'])->assertOk();
        $this->assertFalse((bool) $room->fresh()->boardOn);
    }

    public function test_meeting_guests_open_it_only_while_they_may_share_their_screen(): void
    {
        $room = $this->room();
        $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room);

        $this->board($guest, ['op' => 'show'])->assertOk();

        $room->forceFill(['settings' => MeetRooms::cleanSettings(['guestsScreen' => false], $room->settingsArray())])->save();
        $this->board($guest, ['op' => 'hide'])->assertForbidden();
    }

    public function test_strokes_are_kept_and_the_poll_sends_them_only_to_pages_that_ask(): void
    {
        $room = $this->room();
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room);
        $this->board($host, ['op' => 'show'])->assertOk();

        $first = $this->board($guest, $this->stroke('s1'))->assertOk()->json('data.op');
        $this->assertSame('stroke', $first['kind']);
        $this->assertSame('#2563eb', $first['data']['c']);
        $this->assertSame([100, 200, 300, 400, 500, 600], $first['data']['p']);
        $this->assertSame($first['id'], (int) $room->fresh()->boardOpId);

        // the same stroke again (a retry): nothing new
        $again = $this->board($guest, $this->stroke('s1'))->assertOk()->json('data.op');
        $this->assertSame($first['id'], $again['id']);
        $this->assertSame(1, MeetBoardOp::where('roomId', $room->id)->count());

        $this->poll($host)->assertOk()->assertJsonPath('data.boardOps', null)->assertJsonPath('data.room.board.last', $first['id']);
        $this->poll($host, ['wb' => -1])->assertOk()->assertJsonPath('data.boardOps', null);

        $ops = $this->poll($host, ['wb' => 0])->assertOk()->json('data.boardOps');
        $this->assertCount(1, $ops);
        $this->assertSame('s1', $ops[0]['uid']);
        $this->assertSame($guest['peerId'], $ops[0]['peer']);

        $this->poll($host, ['wb' => $first['id']])->assertOk()->assertJsonPath('data.boardOps', null);
    }

    public function test_nobody_draws_on_a_closed_board_and_guests_only_while_drawing_is_on(): void
    {
        $room = $this->room();
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room);

        $this->board($host, $this->stroke('s1'))->assertStatus(409);

        $this->board($host, ['op' => 'show'])->assertOk();
        $room->forceFill(['settings' => MeetRooms::cleanSettings(['guestsDraw' => false], $room->settingsArray())])->save();

        $this->board($guest, $this->stroke('s2'))->assertForbidden();
        $this->board($host, $this->stroke('s3'))->assertOk();
    }

    public function test_a_webinars_audience_watches_the_board_but_cant_draw_on_it(): void
    {
        $room = $this->room(['mode' => 'webinar']);
        $host = $this->joinAsHost($room);
        $viewer = $this->joinAsGuest($room);

        $this->board($viewer, ['op' => 'show'])->assertForbidden();
        $this->board($host, ['op' => 'show'])->assertOk();
        $this->board($viewer, $this->stroke('s1'))->assertForbidden();
        $this->board($host, $this->stroke('s2'))->assertOk();
        $this->poll($viewer)->assertOk()->assertJsonPath('data.room.board.on', true);
    }

    public function test_strokes_that_are_not_right_are_refused(): void
    {
        $room = $this->room();
        $host = $this->joinAsHost($room);
        $this->board($host, ['op' => 'show'])->assertOk();

        $this->board($host, $this->stroke('a', 'g', ['c' => 'red']))->assertStatus(422);
        $this->board($host, $this->stroke('b', 'g', ['t' => 'laser']))->assertStatus(422);
        $this->board($host, $this->stroke('c', 'g', ['w' => 1]))->assertStatus(422);
        $this->board($host, $this->stroke('d', 'g', ['p' => [1, 2, 3]]))->assertStatus(422);
        $this->board($host, $this->stroke('e', 'g', ['p' => array_fill(0, 2402, 5)]))->assertStatus(413);
        $this->board($host, ['op' => 'stroke', 'g' => 'g', 'data' => ['c' => '#000000', 'w' => 0.004, 't' => 'pen', 'p' => [1, 2]]])->assertStatus(422);
        $this->board($host, ['op' => 'scribble'])->assertStatus(422);

        $this->assertSame(0, MeetBoardOp::where('roomId', $room->id)->count());
    }

    public function test_undo_takes_back_only_your_own_line(): void
    {
        $room = $this->room();
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room);
        $this->board($host, ['op' => 'show'])->assertOk();

        $this->board($guest, $this->stroke('s1', 'line'))->assertOk();
        $this->board($guest, $this->stroke('s2', 'line'))->assertOk();
        $this->board($host, $this->stroke('s3', 'line'))->assertOk();

        $undo = $this->board($guest, ['op' => 'undo', 'uid' => 'u1', 'g' => 'line'])->assertOk()->json('data.op');
        $this->assertSame('undo', $undo['kind']);
        $this->assertSame($guest['peerId'], $undo['peer']);

        $left = MeetBoardOp::where('roomId', $room->id)->orderBy('id')->pluck('uid')->all();
        $this->assertSame(['s3', 'u1'], $left);
    }

    public function test_only_hosts_clear_the_board_and_clearing_drops_the_old_drawing(): void
    {
        $room = $this->room();
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room);
        $this->board($host, ['op' => 'show'])->assertOk();
        $this->board($guest, $this->stroke('s1'))->assertOk();
        $this->board($guest, $this->stroke('s2'))->assertOk();

        $this->board($guest, ['op' => 'clear', 'uid' => 'c0'])->assertForbidden();
        $clear = $this->board($host, ['op' => 'clear', 'uid' => 'c1'])->assertOk()->json('data.op');

        $this->assertSame(['c1'], MeetBoardOp::where('roomId', $room->id)->pluck('uid')->all());
        $ops = $this->poll($guest, ['wb' => 0])->assertOk()->json('data.boardOps');
        $this->assertSame([['clear', $clear['id']]], array_map(fn ($op) => [$op['kind'], $op['id']], $ops));
    }

    public function test_people_not_in_the_room_cant_use_the_board(): void
    {
        $room = $this->room(['settings' => ['lobby' => true]]);
        $this->joinAsHost($room);
        $waiting = $this->joinAsGuest($room);

        $this->board($waiting, ['op' => 'show'])->assertForbidden();
        $this->postJson(route('meet-api.board'), ['op' => 'show'])->assertUnauthorized();
    }

    public function test_prune_takes_the_board_off_the_stage_of_a_room_that_is_not_live(): void
    {
        $room = $this->room();
        $room->forceFill(['boardOn' => true, 'status' => 'idle'])->save();
        $live = $this->room();
        $this->joinAsHost($live);
        $live->forceFill(['boardOn' => true])->save();
        MeetBoardOp::create(['roomId' => $room->id, 'uid' => 'keep', 'kind' => 'stroke', 'data' => '{}', 'createdAt' => now()]);

        $this->artisan('meet:prune')->assertSuccessful();

        $this->assertFalse((bool) $room->fresh()->boardOn);
        $this->assertTrue((bool) $live->fresh()->boardOn);
        $this->assertSame(1, MeetBoardOp::where('roomId', $room->id)->count());
    }
}
