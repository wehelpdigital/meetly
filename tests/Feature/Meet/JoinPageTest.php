<?php

namespace Tests\Feature\Meet;

use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The join page (a code typed with or without dashes, or a pasted link) and
 * the room page: open to guests without a login, never indexed; only the
 * signed-in owner gets the host ticket and the recording addresses; a large
 * room loads the LiveKit client instead of the direct (mesh) connections.
 */
class JoinPageTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
        $this->withoutLiveKit();
    }

    public function test_the_join_page_shows_the_code_form(): void
    {
        $this->get(route('join'))->assertOk()->assertSee('name="code"', false);
    }

    public function test_a_code_typed_in_any_shape_finds_the_room(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        foreach ([$room->code, $room->prettyCode(), strtoupper($room->prettyCode()), ' '.$room->code.' ', $room->joinUrl()] as $typed) {
            $this->get(route('join', ['code' => $typed]))->assertRedirect(route('room', $room->code));
        }
    }

    public function test_an_unknown_or_malformed_code_says_so(): void
    {
        $this->get(route('join', ['code' => 'abc-defg-hjk']))->assertOk()->assertSee('We couldn’t find a meeting with that code');
        $this->get(route('join', ['code' => '!!']))->assertOk()->assertSee('That doesn’t look like a meeting code');
    }

    public function test_guests_open_the_room_without_logging_in(): void
    {
        $room = $this->meetRoom(User::factory()->create(), ['title' => 'Design review', 'passcode' => 'abcd']);

        $response = $this->get(route('room', $room->code))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Design review')
            ->assertSee('meet-app/js/meet-rtc.js', false)
            ->assertDontSee('livekit-client.umd.js', false);

        $config = $this->roomConfig($response->getContent());
        $this->assertNull($config['ticket']);
        $this->assertFalse($config['isOwner']);
        $this->assertTrue($config['hasPasscode']);
        $this->assertArrayNotHasKey('rec', $config);
        $this->assertArrayNotHasKey('roomId', $config);
        $this->assertSame(3, $config['settings']['maxPeople']);
        $this->assertTrue($config['watermark']);
    }

    public function test_the_owner_gets_the_host_ticket_and_recording_addresses(): void
    {
        $owner = User::factory()->onPlan('pro')->create();
        $room = $this->meetRoom($owner, ['passcode' => 'abcd']);

        $config = $this->roomConfig($this->actingAs($owner)->get(route('room', $room->code))->assertOk()->getContent());

        $this->assertTrue($config['isOwner']);
        $this->assertFalse($config['hasPasscode']);
        $this->assertNotNull(MeetRooms::ticketUser($config['ticket'], $room));
        $this->assertSame(route('meet-rec.begin'), $config['rec']['begin']);
        $this->assertSame(route('meetings.index'), $config['roomsUrl']);
        $this->assertSame(10, $config['settings']['maxPeople']);
        $this->assertFalse($config['watermark']);
    }

    public function test_someone_elses_ticket_is_worthless(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $otherRoom = $this->meetRoom($owner);

        $this->assertNull(MeetRooms::ticketUser(MeetRooms::ticket($otherRoom, $owner->id), $room));
        $this->assertNull(MeetRooms::ticketUser('garbage', $room));
        $this->join($room, 'Sneaky', ['ticket' => MeetRooms::ticket($otherRoom, $owner->id)])
            ->assertOk()->assertJsonPath('data.role', 'guest');
    }

    public function test_a_pretty_code_in_the_address_redirects_to_the_room(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        $this->get('/m/'.$room->prettyCode())->assertRedirect(route('room', $room->code));
    }

    public function test_a_missing_room_is_a_friendly_404(): void
    {
        $this->get('/m/zzzzzzzzzz')->assertNotFound()->assertSee('This meeting link doesn');
    }

    public function test_a_large_room_page_loads_the_livekit_client(): void
    {
        $owner = User::factory()->onPlan('pro')->create();
        $room = $this->meetRoom($owner, ['engine' => 'livekit']);

        $response = $this->get(route('room', $room->code))
            ->assertOk()
            ->assertSee('livekit-client.umd.js', false)
            ->assertSee('meet-app/js/meet-livekit.js', false)
            ->assertDontSee('meet-app/js/meet-rtc.js', false);

        $config = $this->roomConfig($response->getContent());
        $this->assertSame('livekit', $config['engine']);
        $this->assertFalse($config['livekit']['configured']);
        $this->assertSame(16, $config['livekit']['maxTiles']);
        $this->assertSame(50, $config['settings']['maxPeople']);
    }

    /**
     * window.MEET from the page.
     *
     * @return array<string, mixed>
     */
    private function roomConfig(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.MEET = (.+?);</script>#s', $html, $m), 'The page carries window.MEET.');

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
