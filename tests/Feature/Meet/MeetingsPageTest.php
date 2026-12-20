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
 * or host; webinars and rooms that grow past 10 people on credits (a paid
 * plan, LiveKit set up, and a balance that covers the estimate).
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

        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Open office hours'])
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

    public function test_free_accounts_see_webinars_and_credits_as_a_starter_feature(): void
    {
        $this->withLiveKit();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('meetings.index'))->assertOk()
            ->assertSee('Webinars, for up to 200 people, come with the Starter plan.')
            ->assertSee(route('billing.index').'#plans', false);
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'mode' => 'webinar'])
            ->assertSessionHasErrors(['mode' => 'Webinars come with the Starter plan.']);
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'useCredits' => '1', 'maxPeople' => 30, 'duration' => 60])
            ->assertSessionHasErrors(['useCredits' => 'Webinars, for up to 200 people, come with the Starter plan.']);
        $this->assertSame(0, MeetRoom::count());
    }

    public function test_a_meeting_cant_be_made_bigger_than_ten_but_a_webinar_can(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $this->giveCredits($user, 100);

        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'useCredits' => '1', 'maxPeople' => 30, 'duration' => 60])
            ->assertSessionHasErrors(['useCredits' => 'A meeting holds up to 10 people. For more, make it a webinar: up to 200 people can join.']);
        $this->assertSame(0, MeetRoom::count());

        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'mode' => 'webinar', 'useCredits' => '1', 'maxPeople' => 200, 'duration' => 60])
            ->assertSessionHasNoErrors();
        $this->assertSame('webinar', MeetRoom::sole()->mode);
    }

    public function test_the_form_points_to_a_webinar_for_more_than_ten_people(): void
    {
        $this->actingAs(User::factory()->onPlan('starter')->create())->get(route('meetings.index'))->assertOk()
            ->assertSee('More than 10 people?')
            ->assertSee('Switch to a webinar');

        $this->actingAs(User::factory()->create())->get(route('meetings.index'))->assertOk()
            ->assertSee('More than 10 people?')
            ->assertDontSee('Switch to a webinar');
    }

    public function test_a_meeting_saved_as_a_big_one_says_it_holds_ten_now_and_can_be_made_a_webinar(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $room = $this->creditRoom($user, ['title' => 'Last town hall'], maxPeople: 50);

        $response = $this->actingAs($user)->get(route('meetings.index'))->assertOk()
            ->assertSee('Holds 10 · make it a webinar for more')
            ->assertDontSee('· credits');
        $form = collect($response->viewData('recent'))->firstWhere('id', $room->id)['form'];
        $this->assertFalse($form['useCredits']);
        $this->assertSame(50, $form['maxPeople']);

        // saving it as a meeting works, and the note goes away
        $this->actingAs($user)->put(route('meetings.update', $room->id), ['title' => 'Last town hall', 'mode' => 'meeting'])->assertSessionHasNoErrors();
        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertDontSee('make it a webinar for more');
    }

    public function test_the_estimate_must_fit_the_credit_balance(): void
    {
        $this->withLiveKit();
        $user = User::factory()->onPlan('starter')->create();
        $this->giveCredits($user, 10);

        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'useCredits' => '1', 'maxPeople' => 30, 'duration' => 120])
            ->assertSessionHasErrors(['useCredits' => 'This could use up to 60 credits (30 people for 2 hours) and you have 10 credits. Buy 50 more credits to save it — you only pay for what is really used.'])
            ->assertSessionHas('buyCredits', 50);
        $this->assertSame(0, MeetRoom::count());

        // a small shortfall still buys at least the minimum
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'useCredits' => '1', 'maxPeople' => 12, 'duration' => 60])
            ->assertSessionHasErrors('useCredits')
            ->assertSessionHas('buyCredits', (int) config('plans.credits.min'));
    }

    public function test_a_refused_save_reopens_the_form_with_a_link_to_buy_what_is_missing(): void
    {
        $this->withLiveKit();
        $user = User::factory()->onPlan('starter')->create();

        $this->actingAs($user)
            // the error bag as the JSON session keeps it (config/session.php serialization)
            ->withSession(['form' => 'new', 'buyCredits' => 50, 'errors' => ['default' => ['format' => ':message', 'messages' => ['useCredits' => ['Not enough credits.']]]]])
            ->get(route('meetings.index'))->assertOk()
            ->assertSee('Not enough credits.')
            ->assertSee(route('billing.index', ['credits' => 50]), false)
            ->assertSee('Buy 50 credits');
    }

    public function test_credit_rooms_take_steps_of_30_minutes_up_to_8_hours(): void
    {
        $this->withLiveKit();
        $user = User::factory()->onPlan('starter')->create();
        $this->giveCredits($user, 1000);

        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'useCredits' => '1', 'maxPeople' => 30, 'duration' => 45])
            ->assertSessionHasErrors('duration');
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'useCredits' => '1', 'maxPeople' => 30, 'duration' => 510])
            ->assertSessionHasErrors('duration');
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Town hall', 'useCredits' => '1', 'maxPeople' => 101, 'duration' => 60])
            ->assertSessionHasErrors('maxPeople');
        $this->assertSame(0, MeetRoom::count());
    }

    public function test_a_paid_account_with_enough_credits_saves_a_webinar_that_grows(): void
    {
        $this->withLiveKit();
        $user = User::factory()->onPlan('starter')->create();
        $this->giveCredits($user, 29);
        $form = ['title' => 'Product launch', 'mode' => 'webinar', 'useCredits' => '1', 'maxPeople' => 200, 'duration' => 90, 'autoStage' => '1'];

        // 200 viewers for an hour and a half, 10 to a credit: 30 credits
        $this->actingAs($user)->post(route('meetings.store'), $form)->assertSessionHasErrors('useCredits')->assertSessionHas('buyCredits', 20);
        $this->giveCredits($user, 1);
        MeetRooms::flush();

        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertSee('Let more than 10 people in');
        $this->actingAs($user)->post(route('meetings.store'), ['maxPeople' => 201] + $form)
            ->assertSessionHasErrors(['maxPeople' => 'With credits a webinar holds 11 to 200 people.']);
        $this->actingAs($user)->post(route('meetings.store'), $form)->assertSessionHasNoErrors()->assertRedirect(route('meetings.index'));

        $room = MeetRoom::where('usersId', $user->id)->sole();
        $this->assertSame('webinar', $room->mode);
        $this->assertSame('p2p', $room->engine);
        $this->assertSame(90, (int) $room->durationMinutes);
        $settings = $room->settingsArray();
        $this->assertTrue($settings['useCredits']);
        $this->assertSame(200, (int) $settings['maxPeople']);
        $this->assertTrue($settings['autoStage']);
        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertSee('Webinar')->assertSee('Up to 200 · credits');
    }

    public function test_a_meeting_without_credits_stays_at_ten(): void
    {
        $this->withLiveKit();
        $user = User::factory()->onPlan('starter')->create();

        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Team sync', 'mode' => 'meeting', 'autoStage' => '1'])
            ->assertSessionHasNoErrors();

        $settings = MeetRoom::where('usersId', $user->id)->sole()->settingsArray();
        $this->assertFalse($settings['useCredits']);
        $this->assertFalse($settings['autoStage']);
        $this->assertSame(10, MeetRooms::maxPeople(MeetRoom::where('usersId', $user->id)->sole()));
    }

    public function test_an_old_large_room_shows_as_a_room_that_uses_credits(): void
    {
        $this->withLiveKit();
        $user = User::factory()->onPlan('pro')->create();
        $room = $this->meetRoom($user, ['engine' => 'livekit', 'title' => 'Last town hall']);
        $settings = (array) $room->settings;
        unset($settings['useCredits'], $settings['maxPeople']);
        $room->forceFill(['settings' => $settings])->save();

        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertSee('Last town hall')->assertSee('· credits');
    }
}
