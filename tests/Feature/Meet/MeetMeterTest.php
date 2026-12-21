<?php

namespace Tests\Feature\Meet;

use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetRooms;
use App\Services\Usage\UsageMeter;
use App\Services\Usage\WebinarMinutes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * What a live run uses up: webinar time while an audience bigger than the
 * plan watches on air, and the month's free minutes while two people are in;
 * what hosts are shown, and what happens when either runs out.
 */
class MeetMeterTest extends TestCase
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

    // ------------------------------------------------------------------
    // Free minutes
    // ------------------------------------------------------------------

    public function test_free_minutes_count_only_while_both_people_are_in(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $host = $this->joinAsHost($room);

        $this->pass(120, [$host]);
        $this->assertSame(0, $this->lastRun($room)->countedSeconds, 'Waiting alone is free.');

        $ana = $this->joinAsGuest($room, 'Ana');
        $this->pass(120, [$host, $ana])->assertJsonPath('data.meter.minutes.cap', 600);
        // the first poll with both in starts the clock: 100 of the 120 seconds lie after it
        $this->assertSame(100, $this->lastRun($room)->countedSeconds);

        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($ana))->assertOk();
        $this->pass(120, [$host]);
        $this->assertSame(100, $this->lastRun($room)->countedSeconds);
        $this->assertSame(599, app(UsageMeter::class)->meetingMinutes($owner)['left']);
    }

    public function test_time_nobody_polled_in_is_not_counted(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $this->poll($host)->assertOk();

        $this->travel(10)->minutes();
        $this->poll($ana)->assertOk();
        $this->poll($host)->assertOk();

        $this->assertLessThanOrEqual(30, $this->lastRun($room)->countedSeconds);
    }

    public function test_starter_meetings_count_nothing(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->pass(120, [$host, $ana])->assertJsonPath('data.meter', null);

        $this->assertSame(0, $this->lastRun($room)->countedSeconds);
    }

    public function test_a_meeting_going_on_when_the_free_minutes_end_can_finish_but_the_next_cant_start(): void
    {
        $owner = User::factory()->create();
        $this->useMinutes($owner, 599);
        $room = $this->meetRoom($owner);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $answer = $this->pass(180, [$host, $ana]);
        $answer->assertJsonPath('data.status', 'in')->assertJsonPath('data.limit', null)
            ->assertJsonPath('data.meter.minutes.left', 0)
            ->assertJsonPath('data.meter.minutes.renews', app(UsageMeter::class)->cycle($owner)[1]->timezone('Asia/Manila')->format('F j'));
        // Ana's page reloads: still this meeting
        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($ana))->assertOk();
        $this->joinAsGuest($room, 'Ana');

        // the next one: the host gets in and sees why nobody else does
        $next = $this->meetRoom($owner);
        $this->joinAsHost($next);
        $this->join($next, 'Ben')->assertStatus(402)->assertJsonPath('message', 'The host’s free meeting time for this month is used up, so this meeting can’t start. Ask them for another time or link.');

        // Starter takes the limit away at once
        $owner->forceFill(['plan' => 'starter', 'plan_started_at' => now(), 'plan_ends_at' => now()->addMonth()])->save();
        MeetRooms::flush();
        $this->joinAsGuest($next, 'Ben');
    }

    public function test_only_hosts_are_told_what_is_left(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->poll($host)->assertOk()->assertJsonPath('data.meter.minutes.left', 600)->assertJsonPath('data.meter.webinar', null);
        $this->poll($ana)->assertOk()->assertJsonPath('data.meter', null);
    }

    // ------------------------------------------------------------------
    // Webinar time
    // ------------------------------------------------------------------

    public function test_webinar_time_runs_only_on_air_and_whatever_the_size_of_the_audience(): void
    {
        $room = $this->webinarRoom(minutes: 120);
        $host = $this->joinAsHost($room);
        $people = [$host, ...$this->fillWithGuests($room, 14)];

        // the audience is in, but the owner is still practising
        $this->pass(60, $people)->assertJsonPath('data.meter.webinar', ['left' => 120, 'spending' => false, 'size' => 10]);

        $this->onAir($host);
        $this->pass(140, $people)->assertJsonPath('data.meter.webinar', ['left' => 118, 'spending' => true, 'size' => 10]);
        $this->assertSame([120, 2], [$this->lastRun($room)->webinarSeconds, $this->lastRun($room)->chargedMinutes]);

        // a break is free again
        $this->postJson(route('meet-api.cast'), ['action' => 'pause'], $this->peerHeaders($host))->assertOk();
        $this->pass(120, $people)->assertJsonPath('data.meter.webinar.left', 118)->assertJsonPath('data.meter.webinar.spending', false);
    }

    public function test_an_audience_the_plan_holds_is_free(): void
    {
        $room = $this->webinarRoom(minutes: 120);
        $host = $this->joinAsHost($room);
        $people = [$host, ...$this->fillWithGuests($room, 9)];
        $this->onAir($host);

        $this->pass(120, $people)->assertJsonPath('data.meter.webinar.spending', false);

        $this->assertSame(0, $this->lastRun($room)->webinarSeconds);
    }

    public function test_a_free_account_s_webinar_uses_its_webinar_time_and_not_its_free_minutes(): void
    {
        $owner = User::factory()->create();
        $this->useMinutes($owner, 600);
        $room = $this->webinarRoom($owner, minutes: 120);
        $host = $this->joinAsHost($room);
        $people = [$host, ...$this->fillWithGuests($room, 4)];
        $this->onAir($host);

        $this->pass(80, $people)->assertJsonPath('data.meter', ['webinar' => ['left' => 119, 'spending' => true, 'size' => 2], 'minutes' => null]);

        $this->assertSame(0, $this->lastRun($room)->countedSeconds);
    }

    public function test_many_polls_at_once_count_the_time_once(): void
    {
        $room = $this->webinarRoom(minutes: 120);
        $host = $this->joinAsHost($room);
        $guests = $this->fillWithGuests($room, 11);
        $this->onAir($host);
        $this->poll($host)->assertOk();

        $this->travel(20)->seconds();
        foreach ([$host, ...$guests, $host] as $someone) {
            $this->poll($someone)->assertOk();
        }

        $this->assertSame(20, $this->lastRun($room)->webinarSeconds);
    }

    public function test_when_the_webinar_time_runs_out_there_are_five_minutes_to_buy_more(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->webinarRoom($owner, minutes: 1);
        $host = $this->joinAsHost($room);
        $people = [$host, ...$this->fillWithGuests($room, 12)];
        $this->onAir($host);

        $limit = $this->pass(100, $people)->json('data.limit');
        $this->assertSame('webinarTime', $limit['reason']);
        $this->assertStringContainsString('webinar time is used up', $limit['message']);
        $this->join($room, 'Late Larry')->assertStatus(409);

        $this->giveWebinarTime($owner, 60);
        $this->pass(40, $people)->assertJsonPath('data.limit', null);
        $this->assertNull($this->lastRun($room)->graceAt);
    }

    public function test_a_free_account_s_webinar_shows_no_meetly_mark_in_its_last_minutes_either(): void
    {
        $room = $this->webinarRoom(User::factory()->create(), minutes: 1);
        $host = $this->joinAsHost($room);
        $people = [$host, ...$this->fillWithGuests($room, 4)];
        $this->onAir($host);
        $this->poll($host)->assertOk()->assertJsonPath('data.mark', false);

        $this->pass(100, $people)->assertJsonPath('data.limit.reason', 'webinarTime')->assertJsonPath('data.mark', false);
    }

    public function test_without_more_the_webinar_ends_and_says_why(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->webinarRoom($owner, minutes: 1);
        $host = $this->joinAsHost($room);
        $people = [$host, ...$this->fillWithGuests($room, 12)];
        $this->onAir($host);

        $answer = $this->pass(440, $people);

        $answer->assertJsonPath('data.status', 'ended')
            ->assertJsonPath('data.message', 'The host’s webinar time ran out, so the webinar ended. Hosts can buy more under Billing.');
        $this->assertSame(['webinarTime', 'ended'], [$this->lastRun($room)->endReason, $this->lastRun($room)->castState]);
        $this->assertSame(0, WebinarMinutes::left($owner));
    }

    // ------------------------------------------------------------------

    /**
     * $seconds go by with everyone in $people polling every 20 seconds. Returns the first one's last answer.
     *
     * @param  list<array<string, mixed>>  $people
     */
    private function pass(int $seconds, array $people): TestResponse
    {
        for ($i = 0; $i < intdiv($seconds, 20); $i++) {
            $this->travel(20)->seconds();
            foreach ($people as $someone) {
                $this->poll($someone)->assertOk();
            }
        }

        return $this->poll($people[0])->assertOk();
    }

    /** @param array<string, mixed> $host */
    private function onAir(array $host): void
    {
        $this->postJson(route('meet-api.cast'), ['action' => 'start'], $this->peerHeaders($host))->assertOk();
    }

    private function useMinutes(User $owner, int $minutes): void
    {
        MeetSession::create(['roomId' => 1, 'usersId' => $owner->id, 'engine' => 'p2p', 'startedAt' => now(), 'endedAt' => now(), 'endReason' => 'empty', 'countedSeconds' => $minutes * 60]);
    }

    private function lastRun(MeetRoom $room): MeetSession
    {
        return MeetSession::where('roomId', $room->id)->latest('id')->firstOrFail();
    }
}
