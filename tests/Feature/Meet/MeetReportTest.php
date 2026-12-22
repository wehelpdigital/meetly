<?php

namespace Tests\Feature\Meet;

use App\Models\LiveComment;
use App\Models\LiveStream;
use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\Product;
use App\Models\ProductEvent;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A meeting's Report tab: who registered and came, the most at once, the
 * minutes watched, what people did (chat, hands, product clicks and codes,
 * with who when Meetly knows them) and its live videos, counted over every
 * run of the room. Before it ever ran, it says so.
 */
class MeetReportTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        MeetRooms::flush();
    }

    public function test_the_report_waits_for_the_first_run(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);

        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()
            ->assertViewHas('report', fn (array $r) => $r['ran'] === false)
            ->assertSee('The report fills in once the meeting runs');
    }

    public function test_the_report_counts_people_what_they_did_and_the_live_video(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner, ['title' => 'Shoe sale']);
        $session = MeetSession::create(['roomId' => $room->id, 'usersId' => $owner->id, 'engine' => 'p2p', 'startedAt' => now()->subHour(), 'endedAt' => now()->subMinutes(10), 'peakPeople' => 3]);
        $ana = MeetRegistration::create(['roomId' => $room->id, 'token' => Str::random(40), 'name' => 'Ana Santos', 'email' => 'ana@example.test', 'joinedAt' => now()->subMinutes(55)]);
        MeetRegistration::create(['roomId' => $room->id, 'token' => Str::random(40), 'name' => 'Ben', 'email' => 'ben@example.test']);
        $this->visit($room, $session, 'Host', 'host', 3000);
        $guest = $this->visit($room, $session, 'Ana Santos', 'guest', 1800, ['registrationId' => $ana->id, 'handAt' => now()->subMinutes(30)]);
        $this->visit($room, $session, 'Carlo', 'guest', 600);
        MeetMessage::create(['roomId' => $room->id, 'participantId' => $guest->id, 'peerId' => $guest->peerId, 'name' => 'Ana Santos', 'body' => 'Hi', 'kind' => 'chat']);
        MeetMessage::create(['roomId' => $room->id, 'participantId' => $guest->id, 'peerId' => $guest->peerId, 'name' => 'Ana Santos', 'body' => 'SHOES1', 'kind' => 'chat']);

        $product = Product::factory()->for($owner)->create(['name' => 'Runner', 'code' => 'SHOES1']);
        ProductEvent::create(['product_id' => $product->id, 'user_id' => $owner->id, 'room_id' => $room->id, 'kind' => 'code', 'source' => 'chat', 'participant_id' => $guest->id, 'registration_id' => $ana->id, 'name' => 'Ana Santos', 'email' => 'ana@example.test']);
        ProductEvent::create(['product_id' => $product->id, 'user_id' => $owner->id, 'room_id' => $room->id, 'kind' => 'click', 'source' => 'popup', 'participant_id' => $guest->id, 'registration_id' => $ana->id, 'name' => 'Ana Santos', 'email' => 'ana@example.test', 'visitor' => 'v1']);
        ProductEvent::create(['product_id' => $product->id, 'user_id' => $owner->id, 'room_id' => $room->id, 'kind' => 'click', 'source' => 'stage', 'visitor' => 'v2']);

        $stream = LiveStream::create(['user_id' => $owner->id, 'room_id' => $room->id, 'title' => 'Shoe sale live', 'status' => 'ended', 'ticket_hash' => hash('sha256', 'x'),
            'targets' => [['id' => 'd1', 'platform' => 'youtube', 'name' => 'My channel'], ['id' => 'd2', 'platform' => 'facebook', 'name' => 'My page']],
            'viewers' => ['d1' => ['now' => 0, 'peak' => 41], 'd2' => ['now' => 0, 'peak' => 17]], 'started_at' => now()->subMinutes(50), 'ended_at' => now()->subMinutes(15)]);
        LiveComment::factory()->count(3)->create(['live_stream_id' => $stream->id, 'room_id' => $room->id, 'platform' => 'youtube', 'target' => 'd1']);
        LiveComment::factory()->create(['live_stream_id' => $stream->id, 'room_id' => $room->id, 'platform' => 'facebook', 'target' => 'd2', 'product_code' => 'SHOES1']);

        $report = $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()->assertSee('Each time it ran')->viewData('report');

        $this->assertTrue($report['ran']);
        $this->assertSame(['registered' => 2, 'came' => 1, 'rate' => 50, 'visits' => 2, 'peak' => 3, 'minutes' => 40, 'averageMinutes' => 20, 'hosts' => 1], $report['people']);
        $this->assertSame(['chat' => 2, 'chatters' => 1, 'hands' => 1, 'files' => 0, 'social' => 4, 'clicks' => 2, 'codes' => 1, 'interacted' => 1], $report['engagement']);
        $this->assertSame(50, $report['sessions'][0]['minutes']);
        $this->assertSame(2, $report['sessions'][0]['people']);

        $live = $report['streams'][0];
        $this->assertSame(35, $live['minutes']);
        $this->assertSame([41, 17], array_column($live['places'], 'peak'));
        $this->assertSame([3, 1], array_column($live['places'], 'comments'));
        $this->assertSame(1, $live['codes']);

        $sold = $report['products'][0];
        $this->assertSame(['Runner', 2, 2, 1], [$sold['name'], $sold['clicks'], $sold['people'], $sold['codes']]);
        $this->assertSame(['popup' => 1, 'stage' => 1], $sold['sources']);
        $this->assertSame(['typed the code', 'clicked'], collect($sold['clickers'])->pluck('source')->sort()->values()->reverse()->values()->all());
        $this->assertSame('ana@example.test', $sold['clickers'][0]['email']);
    }

    public function test_someone_elses_report_stays_closed(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        $this->actingAs(User::factory()->create())->get(route('meetings.show', $room->id))->assertNotFound();
    }

    /** @param  array<string, mixed>  $extra */
    private function visit(MeetRoom $room, MeetSession $session, string $name, string $role, int $seconds, array $extra = []): MeetParticipant
    {
        return MeetParticipant::create([
            'roomId' => $room->id, 'sessionId' => $session->id, 'peerId' => (string) Str::uuid(), 'secretHash' => hash('sha256', $name),
            'name' => $name, 'role' => $role, 'status' => 'left', 'seconds' => $seconds, 'joinedAt' => now()->subMinutes(55), 'leftAt' => now()->subMinutes(10),
        ] + $extra);
    }
}
