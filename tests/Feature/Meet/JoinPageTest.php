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
 * signed-in owner gets the host ticket and the recording addresses; every
 * room loads both connections (direct, and LiveKit for when it grows: its
 * client is loaded then, or at once while the room is on LiveKit); a
 * webinar's page knows its stage.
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
            ->assertSee('meet-app/js/meet-engine.js', false);

        $config = $this->roomConfig($response->getContent());
        $this->assertNull($config['ticket']);
        $this->assertNull($config['webinar']);
        $this->assertNull($config['upgradeUrl']);
        $this->assertNull($config['webinarTimeUrl']);
        $this->assertFalse($config['isOwner']);
        $this->assertTrue($config['hasPasscode']);
        $this->assertArrayNotHasKey('rec', $config);
        $this->assertArrayNotHasKey('roomId', $config);
        $this->assertSame(2, $config['settings']['maxPeople']);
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
        $this->assertArrayNotHasKey('attach', $config['rec']); // recordings stay on the host's computer
        $this->assertSame(route('meetings.index'), $config['roomsUrl']);
        $this->assertSame(route('billing.index').'#webinar-time', $config['webinarTimeUrl']);
        $this->assertSame(10, $config['settings']['maxPeople']);
        $this->assertFalse($config['watermark']);
    }

    public function test_only_the_owner_gets_their_products_and_the_live_videos_comments(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner);

        $html = $this->actingAs($owner)->get(route('room', $room->code))->assertOk()->getContent();
        $config = $this->roomConfig($html);
        $this->assertSame(route('products.list'), $config['products']['list']);
        $this->assertSame(route('meet.comments', $room->code), $config['comments']['url']);
        $this->assertSame(route('meet.comments.window', $room->code), $config['comments']['window']);
        $this->assertStringContainsString('data-tab="comments"', $html);

        $this->app['auth']->forgetGuards();
        $guestHtml = $this->actingAs(User::factory()->create())->get(route('room', $room->code))->assertOk()->getContent();
        $guest = $this->roomConfig($guestHtml);
        $this->assertArrayNotHasKey('products', $guest);
        $this->assertArrayNotHasKey('comments', $guest);
        $this->assertStringNotContainsString('data-tab="comments"', $guestHtml);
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

    public function test_the_goodbye_screen_shows_the_hosts_logo_or_icon_to_everyone(): void
    {
        $owner = User::factory()->create(['brand' => ['goodbye' => 'heart']]);
        $room = $this->meetRoom($owner);

        $this->get(route('room', $room->code))->assertOk()
            ->assertSee('class="mt-pulse mt-pulse-quiet mt-end-icon" data-goodbye="heart"><svg', false)
            ->assertDontSee('<i class="bx bx-door-open"></i></div>', false);

        $owner->forceFill(['brand' => ['goodbye' => 'logo', 'logoPath' => 'media/'.$owner->id.'/brand/logo.png', 'name' => 'Acme Coaching']])->save();
        MeetRooms::flush();
        $this->get(route('room', $room->code))->assertOk()
            ->assertSee('<div class="mt-end-logo"><img src="'.route('media.asset', ['p' => 'media/'.$owner->id.'/brand/logo.png']).'" alt="Acme Coaching"></div>', false);

        $owner->forceFill(['brand' => ['goodbye' => 'logo']])->save();
        MeetRooms::flush();
        $this->get(route('room', $room->code))->assertOk()
            ->assertSee('<div class="mt-pulse mt-pulse-quiet"><i class="bx bx-door-open"></i></div>', false)
            ->assertDontSee('mt-end-logo"', false);
    }

    public function test_a_missing_room_is_a_friendly_404(): void
    {
        $this->get('/m/zzzzzzzzzz')->assertNotFound()->assertSee('This meeting link doesn');
    }

    public function test_the_room_loads_the_fun_filters_and_their_face_model(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        $response = $this->get(route('room', $room->code))
            ->assertOk()
            ->assertSee('meet-app/js/meet-filters.js', false)
            ->assertSee('id="mtFxBtn"', false)
            ->assertSee('id="mtPreFx"', false);

        $config = $this->roomConfig($response->getContent());
        $this->assertStringEndsWith('/face_landmarker.task', $config['faces']['model']);
    }

    public function test_the_room_loads_the_free_layouts_dragging_after_the_whiteboard(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        $this->get(route('room', $room->code))
            ->assertOk()
            ->assertSeeInOrder(['meet-app/js/meet-board.js', 'meet-app/js/meet-arrange.js'], false);
    }

    public function test_the_room_loads_sponsors_after_the_stage_and_before_the_studio_panel(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        $this->get(route('room', $room->code))
            ->assertOk()
            ->assertSeeInOrder(['meet-app/js/meet-stage.js', 'meet-app/js/meet-sponsors.js', 'meet-app/js/meet-ui.js'], false);
    }

    public function test_the_room_offers_a_picture_before_joining_and_inside(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        $this->get(route('room', $room->code))
            ->assertOk()
            ->assertSee('id="mtPreSnap"', false)
            ->assertSee('id="mtSnapBtn"', false)
            ->assertSeeInOrder(['meet-app/js/meet-snap.js', 'meet-app/js/meet-ui.js'], false);
    }

    public function test_the_room_offers_skin_smoothing_before_joining(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        $this->get(route('room', $room->code))
            ->assertOk()
            ->assertSee('id="mtPreLook"', false)
            ->assertSee('id="mtPreLooks"', false)
            ->assertSeeInOrder(['meet-app/js/meet-filters.js', 'meet-app/js/meet-beauty.js', 'meet-app/js/meet-media.js'], false);
    }

    public function test_a_free_account_s_webinar_on_webinar_time_shows_no_meetly_mark(): void
    {
        $owner = User::factory()->create();
        $this->giveWebinarTime($owner, 120);
        $bigWebinar = $this->webinarRoom($owner, minutes: 0);
        $smallWebinar = $this->webinarRoom($owner, maxPeople: 2, minutes: 0);
        $meeting = $this->meetRoom($owner);
        $unpaidOwner = User::factory()->create();
        $unpaidWebinar = $this->webinarRoom($unpaidOwner, minutes: 0);

        $this->assertFalse($this->roomConfig($this->get(route('room', $bigWebinar->code))->getContent())['watermark']);
        $this->assertTrue($this->roomConfig($this->get(route('room', $smallWebinar->code))->getContent())['watermark'], 'It needs no webinar time.');
        $this->assertTrue($this->roomConfig($this->get(route('room', $meeting->code))->getContent())['watermark']);
        $this->assertTrue($this->roomConfig($this->get(route('room', $unpaidWebinar->code))->getContent())['watermark']);

        // every page on the stage follows the poll: webinar time bought during the webinar takes the mark away
        $host = $this->joinAsHost($unpaidWebinar);
        $this->poll($host)->assertOk()->assertJsonPath('data.mark', true);
        $this->giveWebinarTime($unpaidOwner, 60);
        $this->poll($host)->assertOk()->assertJsonPath('data.mark', false);
    }

    public function test_a_webinar_page_knows_its_stage(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create(), ['mode' => 'webinar']);

        $response = $this->get(route('room', $room->code))
            ->assertOk()
            ->assertSee('meet-app/js/meet-webinar.js', false)
            ->assertSee('meet-app/css/meet-webinar.css', false)
            ->assertSee('Webinar code');

        $config = $this->roomConfig($response->getContent());
        $this->assertSame('webinar', $config['mode']);
        $this->assertSame(['seats' => 10, 'startsAt' => null, 'recorded' => null], $config['webinar']); // a live webinar plays no video of its own
        $this->assertNotEmpty($config['api']['stage']);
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
