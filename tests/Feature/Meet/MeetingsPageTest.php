<?php

namespace Tests\Feature\Meet;

use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The Meetings page: listing, scheduling (times typed in Manila time),
 * instant meetings, editing and deleting; suspended accounts can't create
 * or host; large rooms only with LiveKit set up and large-room hours left.
 */
class MeetingsPageTest extends TestCase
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

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->get(route('meetings.index'))->assertRedirect(route('login'));
        $this->post(route('meetings.instant'))->assertRedirect(route('login'));
    }

    public function test_an_empty_page_offers_to_start_or_schedule(): void
    {
        $this->actingAs(User::factory()->create())->get(route('meetings.index'))
            ->assertOk()
            ->assertSee('Meetings')
            ->assertSee('Nothing scheduled')
            ->assertSee('No meetings yet')
            ->assertSee('Schedule a meeting')
            ->assertSee('New meeting');
    }

    public function test_the_page_lists_only_the_users_own_meetings(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->meetRoom($user, ['title' => 'Our product review', 'scheduledAt' => now()->addDay(), 'durationMinutes' => 30, 'passcode' => 'abcd']);
        $this->meetRoom($user, ['title' => 'Monday stand-up']);
        $this->meetRoom($other, ['title' => 'Somebody else’s call']);
        $this->meetRoom($user, ['title' => 'Deleted one', 'delete_status' => 'deleted']);

        $this->actingAs($user)->get(route('meetings.index'))
            ->assertOk()
            ->assertSee('Our product review')
            ->assertSee('Monday stand-up')
            ->assertSee('Standard')
            ->assertSee('Passcode')
            ->assertDontSee('Somebody else’s call')
            ->assertDontSee('Deleted one');
    }

    public function test_a_meeting_is_scheduled_in_manila_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00', 'Asia/Manila'));
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('meetings.store'), [
            'title' => 'Quarterly planning',
            'description' => 'Bring the numbers.',
            'date' => '2026-12-10',
            'time' => '09:30',
            'duration' => 90,
            'engine' => 'p2p',
            'passcode' => 'plan2027',
            'lobby' => '1',
            'muteOnEntry' => '1',
        ])->assertRedirect(route('meetings.index'))->assertSessionHas('created');

        $room = MeetRoom::where('usersId', $user->id)->sole();
        $this->assertSame('Quarterly planning', $room->title);
        $this->assertSame('2026-12-10 09:30', $room->scheduledAt->copy()->timezone('Asia/Manila')->format('Y-m-d H:i'));
        $this->assertSame(90, (int) $room->durationMinutes);
        $this->assertSame('p2p', $room->engine);
        $this->assertSame('plan2027', $room->passcode);
        $this->assertTrue($room->settingsArray()['lobby']);
        $this->assertTrue($room->settingsArray()['muteOnEntry']);
        $this->assertFalse($room->settingsArray()['guestsScreen']);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{10}$/', $room->code);

        $this->actingAs($user)->get(route('meetings.index'))
            ->assertOk()
            ->assertSee('Quarterly planning')
            ->assertSee('Thu, Dec 10 · 9:30 AM', false)
            ->assertSee('Waiting room');
    }

    public function test_a_meeting_without_a_date_is_kept_for_later(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Open office hours', 'engine' => 'p2p'])
            ->assertRedirect(route('meetings.index'));

        $room = MeetRoom::where('usersId', $user->id)->sole();
        $this->assertNull($room->scheduledAt);
        $this->assertNull($room->passcode);
    }

    public function test_the_form_reopens_with_errors_when_something_is_missing(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->from(route('meetings.index'))->post(route('meetings.store'), [
            'title' => '',
            'date' => '2026-12-10',
            'engine' => 'p2p',
            'passcode' => 'no!',
        ])->assertRedirect(route('meetings.index'))
            ->assertSessionHasErrors(['title', 'time', 'passcode'])
            ->assertSessionHas('form', 'new');

        $this->assertSame(0, MeetRoom::count());
    }

    public function test_an_instant_meeting_opens_its_room(): void
    {
        $user = User::factory()->create(['name' => 'Maria Santos']);

        $response = $this->actingAs($user)->post(route('meetings.instant'));

        $room = MeetRoom::where('usersId', $user->id)->sole();
        $response->assertRedirect(route('room', $room->code));
        $this->assertSame('p2p', $room->engine);
        $this->assertStringContainsString('Maria', $room->title);
    }

    public function test_a_meeting_is_edited(): void
    {
        $user = User::factory()->create();
        $room = $this->meetRoom($user, ['title' => 'Old name', 'passcode' => 'abcd1234']);

        $this->actingAs($user)->put(route('meetings.update', $room->id), [
            'title' => 'New name',
            'engine' => 'p2p',
            'guestsScreen' => '1',
        ])->assertRedirect(route('meetings.index'));

        $room->refresh();
        $this->assertSame('New name', $room->title);
        $this->assertNull($room->passcode);
        $this->assertTrue($room->settingsArray()['guestsScreen']);
    }

    public function test_someone_elses_meeting_cant_be_edited_or_deleted(): void
    {
        $room = $this->meetRoom(User::factory()->create(), ['title' => 'Not yours']);
        $intruder = User::factory()->create();

        $this->actingAs($intruder)->put(route('meetings.update', $room->id), ['title' => 'Mine now', 'engine' => 'p2p'])->assertNotFound();
        $this->actingAs($intruder)->delete(route('meetings.destroy', $room->id))->assertNotFound();
        $this->assertSame('Not yours', $room->fresh()->title);
        $this->assertSame('active', $room->fresh()->delete_status);
    }

    public function test_deleting_a_meeting_stops_its_link(): void
    {
        $user = User::factory()->create();
        $room = $this->meetRoom($user, ['title' => 'Retired meeting']);

        $this->actingAs($user)->delete(route('meetings.destroy', $room->id))->assertRedirect(route('meetings.index'));

        $this->assertSame('deleted', $room->fresh()->delete_status);
        $this->get(route('room', $room->code))->assertNotFound();
        $this->join($room)->assertNotFound();
    }

    public function test_a_suspended_account_cant_create_or_host(): void
    {
        $user = User::factory()->suspended()->create();
        $room = $this->meetRoom($user);

        $this->actingAs($user)->post(route('meetings.instant'))->assertSessionHas('error');
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Nope', 'engine' => 'p2p'])->assertSessionHas('error');
        $this->assertSame(1, MeetRoom::count());

        $this->get(route('room', $room->code))->assertForbidden()->assertSee('on hold');
        $this->join($room)->assertForbidden();
    }

    public function test_free_plans_cant_make_large_rooms(): void
    {
        $this->withLiveKit();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertSee('come with the Pro and Business plans');
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'engine' => 'livekit'])
            ->assertSessionHasErrors('engine');
        $this->assertSame(0, MeetRoom::count());
    }

    public function test_large_rooms_are_refused_when_livekit_is_not_set_up(): void
    {
        $user = User::factory()->onPlan('pro')->create();

        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertSee('Large rooms unavailable');
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'engine' => 'livekit'])
            ->assertSessionHasErrors(['engine' => 'Large rooms are switched off on Meetly right now (the large-room server is not set up). Standard rooms work as usual.']);
        $this->assertSame(0, MeetRoom::count());
    }

    public function test_large_rooms_are_refused_without_large_room_hours(): void
    {
        $this->withLiveKit();
        $user = User::factory()->onPlan('pro')->create();
        $earlier = $this->meetRoom($user, ['engine' => 'livekit', 'title' => 'Last town hall']);
        $this->spendLargeRoomMinutes($earlier, (int) config('plans.plans.pro.largeRoomMinutes'));

        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'engine' => 'livekit'])
            ->assertSessionHasErrors('engine');
        $this->assertSame(1, MeetRoom::count());
        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertSee('used all your large-room hours');
    }

    public function test_a_pro_plan_with_livekit_and_hours_makes_a_large_room(): void
    {
        $this->withLiveKit();
        $user = User::factory()->onPlan('pro')->create();

        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertSee('up to 50 people', false);
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'engine' => 'livekit'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('meetings.index'));

        $room = MeetRoom::where('usersId', $user->id)->sole();
        $this->assertSame('livekit', $room->engine);
        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertSee('Large');
    }
}
