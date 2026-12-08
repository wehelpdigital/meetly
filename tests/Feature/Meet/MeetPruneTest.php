<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetSession;
use App\Models\MeetSignal;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * meet:prune, every minute: people who stopped polling are marked gone (and
 * an emptied room's session closes), old signals go, live rooms nobody is
 * in go idle (an unsaved recording there fails), and sessions past their
 * plan's end are closed.
 */
class MeetPruneTest extends TestCase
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

    public function test_it_runs_every_minute(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'meet:prune'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
    }

    public function test_people_who_stopped_polling_are_marked_gone_and_the_session_closes(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $ana = $this->joinAsGuest($room, 'Ana');
        $this->travel(10)->seconds();
        $this->poll($ana)->assertOk();

        $this->travel(3)->minutes();
        $this->artisan('meet:prune')->assertSuccessful();

        $this->assertSame('left', MeetParticipant::where('peerId', $ana['peerId'])->value('status'));
        $this->assertTrue(MeetMessage::where('roomId', $room->id)->where('body', 'Ana left')->exists());
        $session = MeetSession::where('roomId', $room->id)->sole();
        $this->assertSame('empty', $session->endReason);
        $this->assertSame(10, (int) $session->attendeeSeconds);
        $this->assertSame('idle', $room->fresh()->status);
        $this->poll($ana)->assertOk()->assertJsonPath('data.status', 'left');
    }

    public function test_people_still_polling_are_left_alone(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->travel(30)->seconds();
        $this->artisan('meet:prune')->assertSuccessful();

        $this->assertSame('in', MeetParticipant::where('peerId', $ana['peerId'])->value('status'));
        $this->assertNull(MeetSession::where('roomId', $room->id)->sole()->endedAt);
    }

    public function test_old_signals_are_pruned(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $signal = fn ($at) => MeetSignal::create(['roomId' => $room->id, 'fromPeer' => 'a', 'toPeer' => null, 'kind' => 'ice', 'payload' => '{}', 'createdAt' => $at]);
        $old = $signal(now()->subMinutes(11));
        $fresh = $signal(now()->subMinute());

        $this->artisan('meet:prune')->assertSuccessful();

        $this->assertNull(MeetSignal::find($old->id));
        $this->assertNotNull(MeetSignal::find($fresh->id));
    }

    public function test_an_abandoned_live_room_goes_idle_and_its_unsaved_recording_fails(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $host = $this->joinAsHost($room);
        $rec = MeetRecording::create([
            'roomId' => $room->id, 'usersId' => $owner->id, 'title' => 'Unsaved', 'status' => 'recording',
            'startedAtMs' => MeetRooms::nowMs(), 'transcriptStatus' => 'none', 'aiStatus' => 'none', 'delete_status' => 'active',
        ]);
        // the browser vanished without the leave beacon, and the row was marked left elsewhere
        MeetParticipant::where('peerId', $host['peerId'])->update(['status' => 'left']);
        $seen = MeetParticipant::where('peerId', $host['peerId'])->first()->lastSeenAt;

        $this->travel(11)->minutes();
        $this->artisan('meet:prune')->assertSuccessful();

        $this->assertSame('idle', $room->fresh()->status);
        $session = MeetSession::where('roomId', $room->id)->sole();
        $this->assertSame('empty', $session->endReason);
        $this->assertSame($seen->getTimestamp(), $session->endedAt->getTimestamp());
        $this->assertSame('failed', $rec->fresh()->status);
    }

    public function test_a_session_past_its_end_is_closed_at_its_end(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $this->joinAsGuest($room, 'Ana');
        $session = MeetSession::where('roomId', $room->id)->sole();
        // a stray open session nobody polls any more
        $session->forceFill(['endsAt' => now()->subMinutes(5)])->save();
        $room->forceFill(['sessionId' => null])->save();

        $this->artisan('meet:prune')->assertSuccessful();

        $session->refresh();
        $this->assertSame('time', $session->endReason);
        $this->assertSame($session->endsAt->getTimestamp(), $session->endedAt->getTimestamp());
    }

    public function test_a_meeting_with_people_still_in_ends_at_the_plans_limit(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $ana = $this->joinAsGuest($room, 'Ana');
        $session = MeetSession::where('roomId', $room->id)->sole();
        $session->forceFill(['endsAt' => now()->subMinutes(2)])->save();

        $this->artisan('meet:prune')->assertSuccessful();

        $this->assertSame('time', $session->fresh()->endReason);
        $this->assertSame('ended', $room->fresh()->status);
        $this->poll($ana)->assertOk()->assertJsonPath('data.status', 'ended')
            ->assertJsonPath('data.message', 'Free meetings last 1 hour 30 minutes — upgrade for longer.');
    }
}
