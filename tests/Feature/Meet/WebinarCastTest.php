<?php

namespace Tests\Feature\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\WebinarCast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A webinar's broadcast (POST cast, for the owner's page): where to put the
 * feed and the pieces, taking over from another tab, a break, the end; what
 * the audience's page is told; and that nothing stays in the storage. What it
 * costs the owner is MeetMeterTest.
 */
class WebinarCastTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Storage::fake(MediaStorage::diskName());
        MeetRooms::flush();
        $this->freezeSecond();
    }

    private function webinar(): MeetRoom
    {
        return $this->meetRoom(User::factory()->onPlan('starter')->create(), ['mode' => 'webinar']);
    }

    /**
     * @param  array<string, mixed>  $joined
     * @param  array<string, mixed>  $body  {action, take?, from?}
     */
    private function cast(array $joined, array $body): TestResponse
    {
        return $this->postJson(route('meet-api.cast'), $body, $this->peerHeaders($joined));
    }

    private function liveRun(MeetRoom $room): MeetSession
    {
        return MeetSession::where('roomId', $room->id)->latest('id')->firstOrFail();
    }

    /** Puts a file where the broadcast of $room keeps its pieces. */
    private function putPiece(MeetRoom $room, string $file): string
    {
        $path = WebinarCast::FOLDER.'/'.$this->liveRun($room)->castKey.'/'.$file;
        MediaStorage::disk()->put($path, 'piece');

        return $path;
    }

    public function test_the_owners_page_opens_starts_and_gets_the_next_addresses(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);

        $open = $this->cast($host, ['action' => 'open'])->assertOk()->json('data');
        $this->assertSame(['soon', 0, null, false], [$open['state'], $open['take'], $open['startedAt'], $open['mine']]);
        $key = $this->liveRun($room)->castKey;
        $this->assertSame(32, strlen($key));
        $this->assertStringContainsString("live/{$key}/feed.json", $open['feed']['put']);

        $start = $this->cast($host, ['action' => 'start'])->assertOk()->json('data');
        $this->assertSame(1, $start['take']);
        $this->assertSame(now()->getTimestampMs(), $start['startedAt']);
        $this->assertCount(WebinarCast::BATCH, $start['pieces']);
        $this->assertStringContainsString("live/{$key}/1/init.mp4", $start['init']['put']);
        $this->assertStringContainsString("live/{$key}/1/0.m4s", $start['pieces'][0]['get']);
        $this->assertStringContainsString("live/{$key}/1/list.m3u8", $start['list']['put']);

        $more = $this->cast($host, ['action' => 'more', 'take' => 1, 'from' => 60])->assertOk()->json('data.pieces');
        $this->assertSame([60, 119], [$more[0]['n'], end($more)['n']]);
        $this->assertStringContainsString("live/{$key}/1/60.m4s", $more[0]['put']);
        $this->cast($host, ['action' => 'more', 'take' => 1, 'from' => -1])->assertUnprocessable();
        $this->cast($host, ['action' => 'dance'])->assertUnprocessable();
    }

    public function test_only_the_owner_of_a_webinar_can_broadcast(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $cora = $this->joinAsGuest($room, 'Cora');
        $this->hostAction($host, ['action' => 'cohost', 'peerId' => $cora['peerId']])->assertOk();

        foreach (['open', 'start', 'more', 'pause', 'clear'] as $action) {
            $this->cast($ana, ['action' => $action])->assertForbidden();
            $this->cast($cora, ['action' => $action])->assertForbidden();
            $this->cast(['peerId' => $host['peerId'], 'secret' => 'not-it'], ['action' => $action])->assertUnauthorized();
        }
        $this->assertNull($this->liveRun($room)->castKey);

        $meeting = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $this->cast($this->joinAsHost($meeting), ['action' => 'start'])->assertStatus(409);
    }

    public function test_another_tab_takes_over_and_the_first_one_is_told(): void
    {
        $room = $this->webinar();
        $first = $this->joinAsHost($room);
        $this->cast($first, ['action' => 'start'])->assertOk();
        $second = $this->joinAsHost($room);

        $this->cast($second, ['action' => 'open'])->assertOk()->assertJsonPath('data.state', 'live')->assertJsonPath('data.mine', false);
        $this->cast($second, ['action' => 'start'])->assertOk()->assertJsonPath('data.take', 2);

        $this->cast($first, ['action' => 'more', 'take' => 1, 'from' => 60])->assertStatus(409);
        $this->poll($first)->assertOk()->assertJsonPath('data.cast.state', 'live')->assertJsonPath('data.cast.mine', false)->assertJsonPath('data.cast.take', 2);
        $this->poll($second)->assertOk()->assertJsonPath('data.cast.mine', true);
        // the first one's goodbye does not stop the second one's broadcast
        $this->cast($first, ['action' => 'pause'])->assertOk();
        $this->assertSame('live', $this->liveRun($room)->castState);
    }

    public function test_a_page_that_is_gone_is_a_break_that_another_page_can_end(): void
    {
        $room = $this->webinar();
        $this->cast($this->joinAsHost($room), ['action' => 'start'])->assertOk();

        $this->travel(MeetParticipant::GONE_AFTER + 5)->seconds();
        $second = $this->joinAsHost($room);

        $this->poll($second)->assertOk()->assertJsonPath('data.cast.state', 'paused');
        $this->cast($second, ['action' => 'open'])->assertOk()->assertJsonPath('data.state', 'paused');
        $this->cast($second, ['action' => 'start'])->assertOk()->assertJsonPath('data.take', 2);
    }

    public function test_the_audience_is_told_where_the_broadcast_is_and_little_else(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $this->assertNull($this->joinAsGuest($room, 'Ana')['cast'], 'Nothing is there to watch before the owner’s page is.');
        $this->cast($host, ['action' => 'open'])->assertOk();

        $ben = $this->joinAsGuest($room, 'Ben');
        $this->assertStringContainsString($this->liveRun($room)->castKey.'/feed.json', $ben['cast']['url']);
        $this->poll($ben)->assertOk()
            ->assertJsonPath('data.present', 3)
            ->assertJsonPath('data.cast.state', 'soon')
            ->assertJsonMissingPath('data.participants')
            ->assertJsonMissingPath('data.signals')
            ->assertJsonMissingPath('data.scene');
    }

    public function test_the_audience_asks_once_a_half_minute_and_still_counts_as_here(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $this->joinAsGuest($room, 'Ana');

        foreach ([20, 40, 60, 80] as $seconds) {
            $this->travel(20)->seconds();
            $this->poll($host)->assertOk()->assertJsonPath('data.audience.count', 1);
        }
        foreach ([100, 120] as $seconds) {
            $this->travel(20)->seconds();
            $answer = $this->poll($host)->assertOk();
        }
        $answer->assertJsonPath('data.audience.count', 0);
    }

    public function test_leaving_stops_it_for_now_and_ending_the_webinar_for_good(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $this->joinAsGuest($room, 'Ana');
        $this->cast($host, ['action' => 'start'])->assertOk();

        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($host))->assertOk();
        $this->assertSame('paused', $this->liveRun($room)->castState);

        $back = $this->joinAsHost($room);
        $this->cast($back, ['action' => 'start'])->assertOk()->assertJsonPath('data.take', 2);
        $this->hostAction($back, ['action' => 'end'])->assertOk();
        $session = $this->liveRun($room);
        $this->assertSame('ended', $session->castState);
        $this->assertNotNull($session->castEndedAt);
        $this->cast($back, ['action' => 'more', 'take' => 2, 'from' => 60])->assertStatus(409);
    }

    public function test_nothing_stays_in_the_storage(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $this->cast($host, ['action' => 'start'])->assertOk();
        $shown = $this->putPiece($room, '1/0.m4s');
        $recent = $this->putPiece($room, '1/60.m4s');

        // pieces some minutes old go while it is on
        $this->cast($host, ['action' => 'more', 'take' => 1, 'from' => WebinarCast::KEEP + 60])->assertOk();
        MediaStorage::disk()->assertMissing($shown)->assertExists($recent);

        // not before the end, and then all of it
        $this->cast($host, ['action' => 'clear'])->assertOk()->assertJsonPath('data.cleared', false);
        MediaStorage::disk()->assertExists($recent);
        $this->hostAction($host, ['action' => 'end'])->assertOk();
        $this->cast($host, ['action' => 'clear'])->assertOk()->assertJsonPath('data.cleared', true);
        MediaStorage::disk()->assertMissing($recent);
    }

    public function test_the_next_webinar_and_the_housekeeping_clear_what_a_closed_tab_left(): void
    {
        $room = $this->webinar();
        $host = $this->joinAsHost($room);
        $this->cast($host, ['action' => 'start'])->assertOk();
        $left = $this->putPiece($room, '1/0.m4s');
        $this->hostAction($host, ['action' => 'end'])->assertOk();

        $this->artisan('meet:prune')->assertSuccessful();
        MediaStorage::disk()->assertExists($left); // the audience may still be watching the last seconds

        $this->travel(3)->minutes();
        $other = $this->webinar();
        $this->cast($this->joinAsHost($other), ['action' => 'open'])->assertOk();
        MediaStorage::disk()->assertMissing($left);
    }

    public function test_a_run_that_nobody_closed_is_cleared_the_next_day(): void
    {
        $room = $this->webinar();
        $this->cast($this->joinAsHost($room), ['action' => 'start'])->assertOk();
        $left = $this->putPiece($room, '1/0.m4s');

        $this->travel(11)->hours();
        WebinarCast::sweep();
        MediaStorage::disk()->assertExists($left);

        $this->travel(2)->hours();
        WebinarCast::sweep();
        $this->travel(3)->minutes();
        WebinarCast::sweep();
        MediaStorage::disk()->assertMissing($left);
    }
}
