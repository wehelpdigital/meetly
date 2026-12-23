<?php

namespace Tests\Feature\Meet;

use App\Models\CertificateDesign;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Setting a meeting or webinar up before it starts (MeetSetup): a new one (New meeting, or the Schedule form)
 * opens its set-up on its own page before its Studio, the Edit form saves and opens a step (its join form,
 * e-mails, certificates, polls), each step's "Save & next" opens the one after it, and the page, the form and
 * the owner's join screen say what each step holds. Webinars have the same steps; a pre-recorded one ends with
 * its Auto-pilot instead of polls.
 */
class MeetingSetupTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 08:00', 'Asia/Manila'));
    }

    public function test_scheduling_and_setting_up_opens_the_new_meetings_join_form(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('meetings.store'), [
            'title' => 'Product launch',
            'date' => '2026-12-28',
            'time' => '10:00',
            'next' => 'form',
        ]);

        $room = MeetRoom::where('usersId', $user->id)->sole();
        $response->assertSessionHasNoErrors()->assertRedirect(route('meetings.show', $room->id).'#form')->assertSessionMissing('created')
            ->assertSessionHas('success', 'Meeting scheduled. Set it up before it starts, then copy its link and send it to your guests.');
        $this->assertSame('2026-12-28 10:00', $room->scheduledAt->copy()->timezone('Asia/Manila')->format('Y-m-d H:i'));
    }

    public function test_the_form_opens_any_step_after_saving_a_new_or_changed_meeting(): void
    {
        $user = User::factory()->create();

        $made = $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Open office hours', 'next' => 'certificates']);
        $room = MeetRoom::where('usersId', $user->id)->sole();
        $made->assertRedirect(route('meetings.show', $room->id).'#certificates')->assertSessionHas('success', 'Meeting created. Set it up before it starts, then copy its link and send it to your guests.');

        $this->actingAs($user)->put(route('meetings.update', $room->id), ['title' => 'Office hours', 'next' => 'polls'])
            ->assertRedirect(route('meetings.show', $room->id).'#polls')->assertSessionHas('success', 'Meeting saved.');
        $this->assertSame('Office hours', $room->fresh()->title);
    }

    public function test_a_new_one_opens_its_first_step_unless_it_picked_one_and_an_edit_without_one_goes_back_to_the_list(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Stand-up', 'next' => 'webhook'])
            ->assertRedirect(route('meetings.show', MeetRoom::query()->latest('id')->value('id')).'#form')
            ->assertSessionHas('success', 'Meeting created. Set it up before it starts, then copy its link and send it to your guests.');
        $this->actingAs($user)->post(route('meetings.store'), ['title' => 'Retro'])
            ->assertRedirect(route('meetings.show', MeetRoom::query()->latest('id')->value('id')).'#form');
        $room = MeetRoom::where('usersId', $user->id)->where('title', 'Stand-up')->sole();

        $this->actingAs($user)->put(route('meetings.update', $room->id), ['title' => 'Stand-up', 'next' => ['form']])
            ->assertRedirect(route('meetings.index'));
        $this->actingAs($user)->put(route('meetings.update', $room->id), ['title' => 'Stand-up'])
            ->assertRedirect(route('meetings.index'));
    }

    public function test_a_failed_save_reopens_the_form_instead_of_opening_the_step(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->from(route('meetings.index'))->post(route('meetings.store'), ['title' => '', 'next' => 'form'])
            ->assertRedirect(route('meetings.index'))->assertSessionHasErrors('title')->assertSessionHas('form', 'new');
        $this->assertSame(0, MeetRoom::count());
    }

    public function test_each_steps_save_and_next_opens_the_step_after_it(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner, ['scheduledAt' => now()->addDays(3), 'durationMinutes' => 60]);
        $design = CertificateDesign::factory()->create(['user_id' => $owner->id]);
        $page = route('meetings.show', $room->id);

        $this->actingAs($owner)->put(route('meetings.join-form', $room->id), ['enabled' => 1, 'phone' => 'off', 'next' => 'emails'])
            ->assertSessionHasNoErrors()->assertRedirect($page.'#emails');
        $this->actingAs($owner)->put(route('meetings.emails', $room->id), ['reminders' => [['minutes' => 1440]], 'next' => 'certificates'])
            ->assertSessionHasNoErrors()->assertRedirect($page.'#certificates');
        $this->actingAs($owner)->put(route('meetings.certificates', $room->id), ['on' => 1, 'designId' => $design->id, 'rule' => 'minutes', 'minutes' => 30, 'next' => 'polls'])
            ->assertSessionHasNoErrors()->assertRedirect($page.'#polls');

        $room->refresh();
        $this->assertTrue($room->joinForm['enabled']);
        $this->assertSame([1440], $room->reminders['offsets']);
        $this->assertTrue($room->certificates['on']);

        // a plain save stays on its own step
        $this->actingAs($owner)->put(route('meetings.join-form', $room->id), ['enabled' => 1, 'phone' => 'off'])->assertRedirect($page.'#form');
        $this->actingAs($owner)->put(route('meetings.emails', $room->id), ['reminders' => [['minutes' => 60]], 'next' => 'nowhere'])->assertRedirect($page.'#emails');
    }

    public function test_the_meetings_page_shows_the_steps_with_what_each_holds_and_how_to_start(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner, [
            'title' => 'Seminar',
            'scheduledAt' => now()->addDays(3),
            'durationMinutes' => 60,
            'joinForm' => ['enabled' => true, 'phone' => 'off', 'fields' => [
                ['id' => 'company', 'label' => 'Company', 'type' => 'text'],
                ['id' => 'role', 'label' => 'Role', 'type' => 'text'],
                ['id' => 'welcome', 'label' => 'Welcome', 'type' => 'heading'],
            ]],
            'reminders' => ['offsets' => [1440, 60], 'host' => false],
        ]);
        CertificateDesign::factory()->create(['user_id' => $owner->id]);
        $this->actingAs($owner)->post(route('meetings.polls.store', $room->id), ['question' => 'Lunch?', 'options' => "Pizza\nSushi"])->assertSessionHasNoErrors();

        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee("tab: 'form'", false)
            ->assertSee('data-setup-bar="form"', false)
            ->assertSee('data-setup-bar="polls"', false)
            ->assertSee('Before the meeting · Step 1 of 4')
            ->assertSee('Before the meeting · Step 4 of 4')
            ->assertSee('On · 2 questions')
            ->assertSee('2 reminders')
            ->assertSee('1 ready')
            ->assertSee('Save &amp; next: E-mails &amp; reminders', false)
            ->assertSee('Save &amp; next: Polls &amp; Q&amp;A', false)
            ->assertSee('data-setup-done', false)
            ->assertSee('Start the meeting')
            ->assertSee(route('room', $room->code), false);
    }

    public function test_the_edit_form_carries_what_each_step_holds(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner, ['title' => 'Seminar', 'scheduledAt' => now()->addDays(3), 'durationMinutes' => 60, 'reminders' => ['offsets' => [1440, 180, 60], 'host' => false]]);
        foreach (['Lunch?', 'Coffee?'] as $question) {
            $this->actingAs($owner)->post(route('meetings.polls.store', $room->id), ['question' => $question, 'options' => "Yes\nNo"])->assertSessionHasNoErrors();
        }

        $this->actingAs($owner)->get(route('meetings.index'))->assertOk()
            ->assertSee('data-setup-steps', false)
            ->assertSee('data-setup-step="certificates"', false)
            ->assertSee('Schedule &amp; set up', false)
            ->assertDontSee('Schedule only')
            ->assertSee('3 reminders')
            ->assertSee('2 ready')
            ->assertSee('Set up &amp; people', false);
    }

    public function test_scheduling_a_webinar_and_setting_it_up_opens_its_join_form(): void
    {
        $user = User::factory()->create();
        $form = ['title' => 'Product launch', 'maxPeople' => 200, 'duration' => 90, 'autoStage' => '1', 'date' => '2027-03-01', 'time' => '19:00'];

        $made = $this->actingAs($user)->post(route('webinars.store'), $form + ['next' => 'form']);
        $room = MeetRoom::where('usersId', $user->id)->sole();
        $made->assertSessionHasNoErrors()->assertRedirect(route('meetings.show', $room->id).'#form')->assertSessionMissing('created')
            ->assertSessionHas('success', 'Webinar scheduled. Set it up before it starts, then copy its link and send it to your guests.');
        $this->assertSame('webinar', $room->mode);

        $this->actingAs($user)->put(route('webinars.update', $room->id), ['title' => 'Big launch', 'next' => 'emails'] + $form)
            ->assertSessionHasNoErrors()->assertRedirect(route('meetings.show', $room->id).'#emails')->assertSessionHas('success', 'Webinar saved.');
        $this->assertSame('Big launch', $room->fresh()->title);
        $this->actingAs($user)->put(route('webinars.update', $room->id), $form)->assertRedirect(route('webinars.index'));
    }

    public function test_a_live_webinar_has_the_same_four_steps_ending_with_its_polls(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->webinarRoom($owner, ['title' => 'Town hall', 'scheduledAt' => now()->addDays(2), 'durationMinutes' => 90]);
        $design = CertificateDesign::factory()->create(['user_id' => $owner->id]);
        $this->actingAs($owner)->post(route('meetings.polls.store', $room->id), ['question' => 'Lunch?', 'options' => "Pizza\nSushi"])->assertSessionHasNoErrors();

        $this->actingAs($owner)->put(route('meetings.certificates', $room->id), ['on' => 1, 'designId' => $design->id, 'rule' => 'minutes', 'minutes' => 30, 'next' => 'autopilot'])
            ->assertRedirect(route('meetings.show', $room->id).'#certificates');
        $this->actingAs($owner)->put(route('meetings.certificates', $room->id), ['on' => 1, 'designId' => $design->id, 'rule' => 'minutes', 'minutes' => 30, 'next' => 'polls'])
            ->assertRedirect(route('meetings.show', $room->id).'#polls');

        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee('Before the webinar · Step 1 of 4')
            ->assertSee('Before the webinar · Step 4 of 4')
            ->assertSee('data-setup-bar="polls"', false)
            ->assertDontSee('data-setup-bar="autopilot"', false)
            ->assertSee('Save &amp; next: Polls &amp; Q&amp;A', false)
            ->assertSee('Start the webinar');
        $this->actingAs($owner)->get(route('webinars.index'))->assertOk()
            ->assertSee('data-setup-steps', false)
            ->assertSee('Schedule &amp; set up', false)
            ->assertSee('1 ready')
            ->assertSee('Set up &amp; people', false);
    }

    public function test_a_pre_recorded_webinar_ends_with_its_auto_pilot_instead_of_polls(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->webinarRoom($owner, ['webinarKind' => 'recorded', 'scheduledAt' => now()->addDay(), 'durationMinutes' => 10]);
        $room->forceFill(['autopilot' => [
            ['id' => 'b1', 'k' => 'banner', 'at' => 5, 'dur' => 10, 'text' => 'Hello'],
            ['id' => 'b2', 'k' => 'banner', 'at' => 90, 'dur' => 15, 'text' => 'Last chance'],
        ]])->save();
        $design = CertificateDesign::factory()->create(['user_id' => $owner->id]);

        $this->actingAs($owner)->put(route('meetings.certificates', $room->id), ['on' => 1, 'designId' => $design->id, 'rule' => 'minutes', 'minutes' => 5, 'next' => 'polls'])
            ->assertRedirect(route('meetings.show', $room->id).'#certificates');
        $this->actingAs($owner)->put(route('meetings.certificates', $room->id), ['on' => 1, 'designId' => $design->id, 'rule' => 'minutes', 'minutes' => 5, 'next' => 'autopilot'])
            ->assertRedirect(route('meetings.show', $room->id).'#autopilot');

        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee('Before the webinar · Step 4 of 4')
            ->assertSee('data-setup-bar="autopilot"', false)
            ->assertDontSee('data-setup-bar="polls"', false)
            ->assertSee('Save &amp; next: Auto-pilot', false)
            ->assertSee('2 moments')
            ->assertSee('It plays by itself at its time.')
            ->assertSee('Open the webinar');
        $this->actingAs($owner)->get(route('webinars.index'))->assertOk()->assertSee('2 moments');
    }

    public function test_only_the_owner_sees_what_is_set_up_on_the_join_screen(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner, ['joinForm' => ['enabled' => true, 'phone' => 'off', 'fields' => [['id' => 'company', 'label' => 'Company', 'type' => 'text']]]]);
        $this->actingAs($owner)->post(route('meetings.polls.store', $room->id), ['question' => 'Lunch?', 'options' => "Pizza\nSushi"])->assertSessionHasNoErrors();

        $config = $this->roomConfig($this->actingAs($owner)->get(route('room', $room->code))->assertOk()->getContent());
        $this->assertSame(route('meetings.show', $room->id), $config['setup']['url']);
        $this->assertSame([
            ['form', 'Join form', 'On · 1 question', true],
            ['emails', 'E-mails & reminders', 'No date, no reminders', false],
            ['certificates', 'Certificates', 'Off', false],
            ['polls', 'Polls & Q&A', '1 ready', true],
        ], $config['setup']['steps']);

        // (a guest of this one is sent to its join form first: another of the owner's meetings, without one)
        $open = $this->meetRoom($owner);
        $guest = $this->roomConfig($this->actingAs(User::factory()->create())->get(route('room', $open->code))->assertOk()->getContent());
        $this->assertNull($guest['setup']);
    }

    /**
     * window.MEET from the room's page.
     *
     * @return array<string, mixed>
     */
    private function roomConfig(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.MEET = (.+?);</script>#s', $html, $m), 'The page carries window.MEET.');

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
