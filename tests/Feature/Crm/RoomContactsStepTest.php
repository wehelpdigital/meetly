<?php

namespace Tests\Feature\Crm;

use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Models\User;
use App\Services\Crm\Crm;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSetup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * A meeting's Contacts step (on its page, and in the window over its start screen): add its people to the
 * contacts or not, tag them with its name and with tags picked or made there, keep the join form's answers
 * where the host says. A booking page has the same settings; a booked meeting follows its page.
 */
class RoomContactsStepTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
        $this->owner = User::factory()->onPlan('starter')->create();
    }

    public function test_the_step_saves_picked_and_new_tags_and_where_answers_go_then_opens_the_next_step(): void
    {
        $room = $this->meetRoom($this->owner, ['joinForm' => ['enabled' => true, 'fields' => [['id' => 'company', 'label' => 'Company', 'type' => 'text']]]]);
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);
        $someoneElses = CrmTag::factory()->create(['name' => 'Theirs']);
        CrmField::factory()->create(['user_id' => $this->owner->id, 'label' => 'Business', 'key' => 'business']);

        $this->actingAs($this->owner)->put(route('meetings.crm', $room->id), [
            'crm' => [
                'on' => '1', 'tagRoom' => '0', 'fields' => '1',
                'tags' => [$vip->id, $someoneElses->id], 'newTags' => ['  Leads  2027 ', 'VIP'],
                'map' => ['company' => 'business', 'gone' => 'not-a-field'],
            ],
            'next' => 'emails',
        ])->assertSessionHasNoErrors()->assertRedirect(route('meetings.show', $room->id).'#emails');

        $leads = CrmTag::where('user_id', $this->owner->id)->where('name', 'Leads 2027')->sole();
        $this->assertSame(['on' => true, 'tagRoom' => false, 'tags' => [$vip->id, $leads->id], 'fields' => true, 'map' => ['company' => 'business']], Crm::settings($room->fresh()));
        $this->assertSame(0, CrmTag::where('name', 'VIP')->where('user_id', '!=', $this->owner->id)->count());
    }

    public function test_turning_it_off_keeps_the_rest_and_comes_back_to_the_window(): void
    {
        $room = $this->meetRoom($this->owner);

        $this->actingAs($this->owner)->put(route('meetings.crm', $room->id), ['crm' => ['on' => '0', 'tagRoom' => '1', 'fields' => '1'], 'frame' => '1'])
            ->assertRedirect(MeetSetup::window($room, 'crm'))
            ->assertSessionHas('success', 'Its people are not added to your contacts. The ones already there stay.');

        $this->assertFalse(Crm::settings($room->fresh())['on']);
        $this->assertTrue(Crm::settings($room->fresh())['tagRoom']);
    }

    public function test_nobody_changes_another_hosts_meeting(): void
    {
        $room = $this->meetRoom($this->owner);

        $this->actingAs(User::factory()->create())->put(route('meetings.crm', $room->id), ['crm' => ['on' => '0']])->assertNotFound();
        $this->assertNull($room->fresh()->crm);
    }

    public function test_the_tab_shows_the_settings_and_each_question_with_where_it_goes(): void
    {
        $room = $this->meetRoom($this->owner, ['title' => 'Camera basics', 'joinForm' => ['enabled' => true, 'fields' => [
            ['id' => 'company', 'label' => 'Company', 'type' => 'text'],
            ['id' => 'hello', 'label' => 'Welcome', 'type' => 'heading'],
        ]]]);
        CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'Customers']);

        $this->actingAs($this->owner)->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee('data-setup-bar="crm"', false)
            ->assertSee('Add people to my contacts')
            ->assertSee('Camera basics')
            ->assertSee('Customers')
            ->assertSee('name="crm[map][company]"', false)
            ->assertDontSee('name="crm[map][hello]"', false)
            ->assertSee('Its own field: Company')
            ->assertSee('can’t be saved', false);

        $this->actingAs($this->owner)->get(MeetSetup::window($room, 'crm'))->assertOk()->assertSee("tab: 'crm'", false);
    }

    public function test_a_booking_page_keeps_its_own_settings_and_its_meetings_follow_them(): void
    {
        $page = BookingPage::factory()->for($this->owner, 'owner')->create(['title' => 'Discovery call']);
        $form = [
            'title' => 'Discovery call', 'durationMinutes' => 30, 'timezone' => 'Asia/Manila', 'bufferMinutes' => 0, 'minNoticeMinutes' => 0, 'maxDaysAhead' => 30,
            'availability' => ['mon' => ['on' => '1', 'start' => '09:00', 'end' => '17:00']],
        ];

        $this->actingAs($this->owner)->put(route('bookings.update', $page->id), $form + ['crm' => ['on' => '1', 'tagRoom' => '0', 'fields' => '0', 'newTags' => ['Booked a call']]])
            ->assertSessionHasNoErrors();
        $settings = Crm::pageSettings($page->fresh());
        $this->assertFalse($settings['tagRoom']);
        $this->assertSame([CrmTag::where('name', 'Booked a call')->value('id')], $settings['tags']);

        $this->actingAs($this->owner)->put(route('bookings.update', $page->id), $form)->assertSessionHasNoErrors();
        $this->assertSame($settings, Crm::pageSettings($page->fresh()), 'a form without the section keeps it');

        $room = $this->meetRoom($this->owner, ['title' => 'Discovery call with Ana']);
        $booking = Booking::create([
            'bookingPageId' => $page->id, 'usersId' => $this->owner->id, 'roomId' => $room->id, 'name' => 'Ana', 'email' => 'ana@example.com',
            'startsAt' => now()->addDay(), 'endsAt' => now()->addDay()->addMinutes(30), 'status' => 'confirmed', 'cancelToken' => Booking::newToken(),
        ]);
        $room->forceFill(['bookingId' => $booking->id])->save();

        $this->assertSame($settings, Crm::settings($room->fresh()));
        $this->assertSame('Discovery call', Crm::tagName($room->fresh()));
        $this->actingAs($this->owner)->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee('data-crm-booking', false)->assertSee(route('bookings.edit', $page->id), false)
            ->assertSee('As its booking page says');
        $this->actingAs($this->owner)->get(route('bookings.edit', $page->id))->assertOk()->assertSee('data-booking-crm', false)->assertSee('Booked a call');
    }
}
