<?php

namespace Tests\Feature\Crm;

use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Bookings\BookingMaker;
use App\Services\Crm\Crm;
use App\Services\Crm\GuestPass;
use App\Services\Meet\MeetRooms;
use App\Support\PublicUrl;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * People are kept in the host's contacts by themselves: someone who fills in a join form (a meeting's, a
 * webinar's), books a time, or joins signed in to LemonJuice. The same e-mail is the same contact: a second
 * registration fills in what was missing and adds tags and fields, never wiping anything. A meeting's settings
 * say whether its people are kept, which tags they get and where their answers go.
 */
class CrmAutoSaveTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        MeetRooms::flush();
        $this->withoutDefer();
        PublicUrl::resolveUsing(fn () => ['93.184.216.34']);
        $this->owner = User::factory()->onPlan('starter')->create();
    }

    protected function tearDown(): void
    {
        PublicUrl::resolveUsing(null);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $attributes */
    private function formRoom(array $attributes = []): MeetRoom
    {
        return $this->meetRoom($this->owner, array_merge([
            'title' => 'Vlogging for beginners',
            'scheduledAt' => now()->addDay(),
            'joinForm' => [
                'enabled' => true,
                'phone' => 'optional',
                'fields' => [
                    ['id' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => false],
                    ['id' => 'level', 'label' => 'Your level', 'type' => 'radio', 'required' => false, 'options' => ['New', 'Some', 'Pro']],
                    ['id' => 'news', 'label' => 'Send me news', 'type' => 'checkbox', 'required' => false],
                ],
            ],
        ], $attributes));
    }

    /** @param  array<string, mixed>  $body */
    private function register(MeetRoom $room, array $body): void
    {
        $this->post(route('room.register.store', $room->code), $body + ['name' => 'Ana Santos', 'email' => 'Ana@Example.com'])->assertRedirect();
    }

    public function test_registering_keeps_the_person_with_the_meetings_tag_their_answers_and_when(): void
    {
        $room = $this->formRoom();

        $this->register($room, ['phone' => '0917 123 4567', 'answers' => ['company' => 'Acme', 'level' => 'Some', 'news' => '1']]);

        $contact = CrmContact::sole();
        $this->assertSame($this->owner->id, $contact->user_id);
        $this->assertSame('ana@example.com', $contact->email);
        $this->assertSame('Ana Santos', $contact->name);
        $this->assertSame('0917 123 4567', $contact->phone);
        $this->assertSame('form', $contact->source);
        $this->assertSame(['company' => 'Acme', 'your_level' => 'Some', 'send_me_news' => 'Yes'], $contact->fields);
        $this->assertSame(['Vlogging for beginners'], $contact->tags->pluck('name')->all());
        $this->assertTrue((bool) $contact->tags->first()->pivot->auto);
        $this->assertSame($room->id, (int) $contact->tags->first()->pivot->room_id);

        $fields = CrmField::where('user_id', $this->owner->id)->orderBy('position')->get();
        $this->assertSame(['company' => 'text', 'your_level' => 'choice', 'send_me_news' => 'yes_no'], $fields->pluck('type', 'key')->all());
        $this->assertSame(['New', 'Some', 'Pro'], $fields[1]->options);

        $activity = CrmActivity::sole();
        $this->assertSame('registered', $activity->kind);
        $this->assertSame($room->id, $activity->room_id);
        $this->assertSame('form', $activity->data['source']);
        $this->assertSame('reg:'.MeetRegistration::sole()->id, $activity->ref);
    }

    public function test_a_webinars_registrants_come_from_the_webinar_and_registering_again_is_not_kept_twice(): void
    {
        $room = $this->formRoom(['mode' => 'webinar', 'title' => 'Camera kit launch']);

        $this->register($room, ['answers' => ['company' => 'Acme']]);
        $this->register($room, ['answers' => ['company' => 'Acme Studio']]);

        $contact = CrmContact::sole();
        $this->assertSame('webinar', $contact->source);
        $this->assertSame('Acme Studio', $contact->fields['company']);
        $this->assertSame(1, CrmActivity::where('kind', 'registered')->count());
    }

    public function test_the_same_email_in_another_meeting_merges_and_never_wipes(): void
    {
        $first = $this->formRoom();
        $this->register($first, ['answers' => ['company' => 'Acme']]);
        CrmContact::sole()->forceFill(['notes' => 'Bought the kit'])->save();

        $second = $this->formRoom(['title' => 'Editing on a phone']);
        $this->register($second, ['name' => 'Someone Else', 'phone' => '0918 000 0000', 'answers' => ['company' => '', 'level' => 'Pro']]);

        $contact = CrmContact::sole();
        $this->assertSame('Ana Santos', $contact->name);
        $this->assertSame('0918 000 0000', $contact->phone);
        $this->assertSame('Bought the kit', $contact->notes);
        $this->assertSame('Acme', $contact->fields['company']);
        $this->assertSame('Pro', $contact->fields['your_level']);
        $this->assertEqualsCanonicalizing(['Vlogging for beginners', 'Editing on a phone'], $contact->tags->pluck('name')->all());
        $this->assertSame(2, CrmActivity::where('kind', 'registered')->count());
    }

    public function test_a_meeting_that_keeps_no_contacts_keeps_nobody(): void
    {
        $room = $this->formRoom(['crm' => ['on' => false]]);

        $this->register($room, ['answers' => ['company' => 'Acme']]);

        $this->assertSame(1, MeetRegistration::count());
        $this->assertSame(0, CrmContact::count());
        $this->assertSame(0, CrmActivity::count());
    }

    public function test_picked_tags_without_the_meetings_own(): void
    {
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);
        $theirs = CrmTag::factory()->create(['name' => 'Not yours']);
        $room = $this->formRoom(['crm' => ['tagRoom' => false, 'tags' => [$vip->id, $theirs->id]]]);

        $this->register($room, []);

        $this->assertSame(['VIP'], CrmContact::sole()->tags->pluck('name')->all());
        $this->assertSame(0, CrmTag::where('name', 'Vlogging for beginners')->count());
    }

    public function test_answers_go_where_the_meeting_maps_them_and_can_be_left_out(): void
    {
        CrmField::factory()->create(['user_id' => $this->owner->id, 'label' => 'Business', 'key' => 'business']);
        $room = $this->formRoom(['crm' => ['map' => ['company' => 'business', 'level' => '']]]);

        $this->register($room, ['answers' => ['company' => 'Acme', 'level' => 'New', 'news' => '0']]);

        $this->assertSame(['business' => 'Acme', 'send_me_news' => 'No'], CrmContact::sole()->fields);
        $this->assertFalse(CrmField::where('key', 'company')->exists());
    }

    public function test_answers_are_not_kept_when_the_meeting_says_so(): void
    {
        $room = $this->formRoom(['crm' => ['fields' => false]]);

        $this->register($room, ['answers' => ['company' => 'Acme']]);

        $this->assertNull(CrmContact::sole()->fields);
        $this->assertSame(0, CrmField::count());
    }

    public function test_each_host_keeps_their_own_contacts(): void
    {
        $other = User::factory()->onPlan('starter')->create();
        $theirs = $this->meetRoom($other, ['title' => 'Their class', 'scheduledAt' => now()->addDay(), 'joinForm' => ['enabled' => true, 'fields' => []]]);

        $this->register($this->formRoom(), []);
        $this->register($theirs, []);

        $this->assertSame(1, CrmContact::where('user_id', $this->owner->id)->count());
        $this->assertSame(1, CrmContact::where('user_id', $other->id)->count());
        $this->assertSame(['Their class'], CrmContact::where('user_id', $other->id)->sole()->tags->pluck('name')->all());
    }

    public function test_someone_signed_in_joins_with_a_pass_and_is_kept_but_not_the_host(): void
    {
        $room = $this->meetRoom($this->owner, ['title' => 'Open office hours']);
        $guest = User::factory()->create(['name' => 'Bea Cruz', 'email' => 'bea@example.com']);

        $this->assertNull(GuestPass::forPage($room, $this->owner));
        $this->assertNull(GuestPass::user(GuestPass::for($room, $this->owner), $room));
        $this->joinAsHost($room);
        $this->joinAsGuest($room, 'Bea', ['who' => GuestPass::for($room, $guest)]);

        $contact = CrmContact::sole();
        $this->assertSame('bea@example.com', $contact->email);
        $this->assertSame('Bea', $contact->name);
        $this->assertSame('join', $contact->source);
        $this->assertSame(['Open office hours'], $contact->tags->pluck('name')->all());
        $this->assertSame(['joined'], CrmActivity::pluck('kind')->all());
    }

    public function test_a_pass_for_another_room_or_an_expired_one_is_ignored(): void
    {
        $room = $this->meetRoom($this->owner);
        $guest = User::factory()->create();
        $elsewhere = GuestPass::for($this->meetRoom($this->owner), $guest);
        $old = GuestPass::for($room, $guest);
        $this->travel(GuestPass::HOURS + 1)->hours();

        $this->joinAsGuest($room, 'One', ['who' => $elsewhere]);
        $this->joinAsGuest($room, 'Two', ['who' => $old]);

        $this->assertSame(0, CrmContact::count());
    }

    public function test_the_room_page_offers_a_pass_only_to_someone_else_signed_in_when_contacts_are_kept(): void
    {
        $room = $this->meetRoom($this->owner);
        $quiet = $this->meetRoom($this->owner, ['crm' => ['on' => false]]);
        $guest = User::factory()->create();

        $this->actingAs($guest)->get(route('room', $room->code))->assertOk()->assertSee('"guestPass":"', false);
        $this->actingAs($guest)->get(route('room', $quiet->code))->assertOk()->assertSee('"guestPass":null', false);
        $this->actingAs($this->owner)->get(route('room', $room->code))->assertOk()->assertSee('"guestPass":null', false);
    }

    public function test_a_guest_with_no_email_is_not_kept(): void
    {
        $room = $this->meetRoom($this->owner);

        $this->joinAsGuest($room, 'Walk-in');

        $this->assertSame(0, CrmContact::count());
    }

    public function test_booking_keeps_the_booker_tagged_with_the_page_and_cancelling_is_kept_too(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 06:00', 'Asia/Manila'));
        $page = BookingPage::factory()->for($this->owner, 'owner')->create([
            'title' => 'Discovery call',
            'questions' => ['phone' => 'off', 'fields' => [['id' => 'goal', 'label' => 'Your goal', 'type' => 'text']]],
        ]);
        $start = CarbonImmutable::parse('2026-12-15 09:00', 'Asia/Manila');

        $booking = app(BookingMaker::class)->book($page, $start, [
            'name' => 'Carla Reyes', 'email' => 'carla@example.com', 'phone' => null, 'notes' => 'About the course',
            'answers' => ['goal' => ['label' => 'Your goal', 'value' => 'Grow my shop']], 'timezone' => 'Asia/Manila', 'ip' => null, 'userAgent' => null,
        ]);

        $contact = CrmContact::sole();
        $this->assertSame('booking', $contact->source);
        $this->assertSame(['your_goal' => 'Grow my shop'], $contact->fields);
        $this->assertSame(['Discovery call'], $contact->tags->pluck('name')->all());
        $booked = CrmActivity::sole();
        $this->assertSame('booked', $booked->kind);
        $this->assertSame($booking->id, $booked->data['booking_id']);
        $this->assertSame('About the course', $booked->data['notes']);

        app(BookingMaker::class)->cancel($booking->fresh(), 'guest');

        $this->assertSame(['booked', 'booking_cancelled'], CrmActivity::orderBy('id')->pluck('kind')->all());
        $this->assertSame('guest', CrmActivity::where('kind', 'booking_cancelled')->sole()->data['by']);
    }

    public function test_a_booking_page_that_keeps_no_contacts_keeps_nobody(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 06:00', 'Asia/Manila'));
        $page = BookingPage::factory()->for($this->owner, 'owner')->create(['crm' => ['on' => false]]);

        $booking = app(BookingMaker::class)->book($page, CarbonImmutable::parse('2026-12-15 09:00', 'Asia/Manila'), [
            'name' => 'Carla', 'email' => 'carla@example.com', 'phone' => null, 'answers' => [], 'timezone' => null, 'notes' => null, 'ip' => null, 'userAgent' => null,
        ]);

        $this->assertInstanceOf(Booking::class, $booking);
        $this->assertSame(0, CrmContact::count());
        $this->assertFalse(Crm::settings(MeetRoom::find($booking->roomId))['on']);
    }

    public function test_a_broken_contact_never_stops_a_registration(): void
    {
        $room = $this->formRoom();
        CrmContact::creating(fn () => throw new \RuntimeException('The contacts are down'));

        $this->register($room, ['answers' => ['company' => 'Acme']]);

        $this->assertSame(1, MeetRegistration::count());
        $this->assertSame(0, CrmContact::count());
    }
}
