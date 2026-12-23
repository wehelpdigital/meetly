<?php

namespace Tests\Feature\Meet;

use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The Meetings page: listing, scheduling (times typed in Manila time),
 * instant meetings, editing and deleting; suspended accounts can't create
 * or host; what a meeting holds on each plan; webinars live on their own page
 * (WebinarsPageTest).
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
            ->assertSee('Meeting')
            ->assertSee('Passcode')
            ->assertDontSee('Somebody else’s call')
            ->assertDontSee('Deleted one');
    }

    public function test_deleting_a_meeting_asks_in_the_sites_own_dialog(): void
    {
        $user = User::factory()->create();
        $this->meetRoom($user, ['title' => 'Monday stand-up']);

        $this->actingAs($user)->get(route('meetings.index'))
            ->assertOk()
            ->assertSee('data-confirm="Delete “Monday stand-up”?"', false)
            ->assertSee('data-confirm-ok="Delete meeting"', false)
            ->assertSee('role="alertdialog"', false)
            ->assertDontSee('confirm(', false);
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
            'passcode' => 'plan2027',
            'lobby' => '1',
            'muteOnEntry' => '1',
        ])->assertRedirect(route('meetings.show', MeetRoom::query()->latest('id')->value('id')).'#form');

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

        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Open office hours'])
            ->assertRedirect(route('meetings.show', MeetRoom::query()->latest('id')->value('id')).'#form');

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
            'passcode' => 'no!',
        ])->assertRedirect(route('meetings.index'))
            ->assertSessionHasErrors(['title', 'time', 'passcode'])
            ->assertSessionHas('form', 'new');

        $this->assertSame(0, MeetRoom::count());
    }

    public function test_an_instant_meeting_opens_its_set_up_before_its_room(): void
    {
        $user = User::factory()->create(['name' => 'Maria Santos']);

        $response = $this->actingAs($user)->post(route('meetings.instant'));

        $room = MeetRoom::where('usersId', $user->id)->sole();
        $response->assertRedirect(route('meetings.show', $room->id).'#form')
            ->assertSessionHas('success', 'Your meeting is ready. Set it up before it starts, or press Start to begin now.');
        $this->actingAs($user)->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee('data-setup-bar="form"', false)
            ->assertSee('Start the meeting now')
            ->assertSee('href="'.route('room', $room->code).'"', false);
        $this->assertSame('p2p', $room->engine);
        $this->assertStringContainsString('Maria', $room->title);
    }

    public function test_a_meeting_is_edited(): void
    {
        $user = User::factory()->create();
        $room = $this->meetRoom($user, ['title' => 'Old name', 'passcode' => 'abcd1234']);

        $this->actingAs($user)->put(route('meetings.update', $room->id), [
            'title' => 'New name',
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

        $this->actingAs($intruder)->put(route('meetings.update', $room->id), ['title' => 'Mine now'])->assertNotFound();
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
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Nope'])->assertSessionHas('error');
        $this->assertSame(1, MeetRoom::count());

        $this->get(route('room', $room->code))->assertForbidden()->assertSee('on hold');
        $this->join($room)->assertForbidden();
    }

    public function test_the_page_says_what_a_meeting_holds_on_each_plan_and_where_webinars_are(): void
    {
        $this->actingAs(User::factory()->create())->get(route('meetings.index'))->assertOk()
            ->assertSee('On Free, a meeting is 1-on-1:')
            ->assertSee('Get Starter')
            ->assertSee('On Free: 1-on-1 meetings, 600 minutes a month, no time limit.')
            ->assertSee(route('webinars.index'), false);

        $this->actingAs(User::factory()->onPlan('starter')->create())->get(route('meetings.index'))->assertOk()
            ->assertSee('A meeting holds up to 10 people,')
            ->assertSee('On Starter: up to 10 people, unlimited meetings, no time limit.')
            ->assertDontSee('Get Starter');
    }

    public function test_meetings_and_webinars_are_listed_and_changed_each_on_their_own_page(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $webinar = $this->webinarRoom($user, ['title' => 'Product launch']);
        $this->meetRoom($user, ['title' => 'Monday stand-up']);
        $this->meetRoom($user, ['title' => 'Podcast with Ana', 'mode' => 'talk']);

        $this->actingAs($user)->get(route('meetings.index'))->assertOk()
            ->assertSee('Monday stand-up')->assertSee('Podcast with Ana')->assertDontSee('Product launch');
        $this->actingAs($user)->get(route('webinars.index'))->assertOk()
            ->assertSee('Product launch')->assertDontSee('Monday stand-up');

        $this->actingAs($user)->put(route('meetings.update', $webinar->id), ['title' => 'Now a meeting'])->assertNotFound();
        $this->actingAs($user)->delete(route('meetings.destroy', $webinar->id))->assertNotFound();
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'mode' => 'webinar'])
            ->assertSessionHasErrors(['mode' => 'Make webinars on the Webinars page.']);
        $this->assertSame(3, MeetRoom::count());
    }

    public function test_the_meeting_form_cant_make_a_bigger_room(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $this->giveWebinarTime($user, 600);

        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'maxPeople' => 200, 'autoStage' => '1'])->assertSessionHasNoErrors();

        $room = MeetRoom::where('usersId', $user->id)->sole();
        $this->assertSame('meeting', $room->mode);
        $this->assertFalse($room->settingsArray()['autoStage']);
        $this->assertSame(10, MeetRooms::maxPeople($room));
    }

    public function test_the_month_s_free_minutes_are_shown_when_they_run_low(): void
    {
        $user = User::factory()->create();
        $used = fn (int $minutes) => MeetSession::create(['roomId' => 1, 'usersId' => $user->id, 'engine' => 'p2p', 'startedAt' => now(), 'endedAt' => now(), 'countedSeconds' => $minutes * 60]);

        $used(530);
        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertDontSee('data-minutes-low', false);
        $used(30);
        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertSee('40 of your 600 free minutes are left');
        $used(40);
        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertSee('Your 600 free minutes for this month are used up.');
    }
}
