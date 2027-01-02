<?php

namespace Tests\Feature\Bookings;

use App\Mail\BookingCancelledMail;
use App\Mail\BookingConfirmedMail;
use App\Mail\BookingReceivedMail;
use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\User;
use App\Support\PublicUrl;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Booking a time on a host's page: a visitor in Los Angeles picks a time
 * shown in their own zone and the meeting lands at that instant in the
 * host's Philippine time (a scheduled meeting with reminders, the booker's
 * personal link, both sides e-mailed, the webhook told). No double booking;
 * the booker or the host can cancel. A page whose owner has no paid plan,
 * or that is paused, isn't taking bookings. "Now" is Monday Dec 14, 2026,
 * 6:00 AM Philippine time.
 */
class BookingFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        $this->withoutDefer();
        PublicUrl::resolveUsing(fn () => ['93.184.216.34']);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 06:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        PublicUrl::resolveUsing(null);
        parent::tearDown();
    }

    /** Tuesday Dec 15, 2026, 9:00 AM Philippine time (Monday 5:00 PM in Los Angeles), in UTC ms. */
    private function tuesdayNineAm(): int
    {
        return CarbonImmutable::parse('2026-12-15 09:00', 'Asia/Manila')->getTimestampMs();
    }

    /** @param  array<string, mixed>  $fields */
    private function book(BookingPage $page, array $fields = []): TestResponse
    {
        return $this->post(route('book.store', $page->slug), array_merge([
            'start' => $this->tuesdayNineAm(),
            'tz' => 'America/Los_Angeles',
            'name' => 'Grace Hopper',
            'email' => 'Grace@Example.com',
            'notes' => 'About the website.',
        ], $fields));
    }

    public function test_the_booking_page_shows_in_the_hosts_brand(): void
    {
        $owner = User::factory()->onPlan('starter')->create(['name' => 'Dr. Maria Santos']);
        $page = BookingPage::factory()->for($owner, 'owner')->create(['title' => 'Dental consult', 'description' => 'Bring your x-rays.']);

        $this->get(route('book.show', $page->slug))
            ->assertOk()
            ->assertSee('Dental consult')
            ->assertSee('Bring your x-rays.')
            ->assertSee('Dr. Maria Santos')
            ->assertSee('Times are shown in')
            ->assertSee('Confirm booking')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** On a phone a long description shows three lines and a Read more button, so the calendar keeps its room. */
    public function test_a_long_description_offers_read_more_and_a_short_one_does_not(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $long = BookingPage::factory()->for($owner, 'owner')->create(['description' => str_repeat('We go through your goals, your budget and the next steps. ', 3)]);
        $lines = BookingPage::factory()->for($owner, 'owner')->create(['description' => "Bring:\nyour x-rays\nyour questions"]);
        $short = BookingPage::factory()->for($owner, 'owner')->create(['description' => 'Bring your x-rays.']);

        $this->get(route('book.show', $long->slug))->assertOk()->assertSee('Read more');
        $this->get(route('book.show', $lines->slug))->assertOk()->assertSee('Read more');
        $this->get(route('book.show', $short->slug))->assertOk()->assertSee('Bring your x-rays.')->assertDontSee('Read more');
    }

    public function test_a_visitor_in_los_angeles_books_a_time_that_lands_in_philippine_time(): void
    {
        $owner = User::factory()->onPlan('starter')->create(['email' => 'host@example.com']);
        $page = BookingPage::factory()->for($owner, 'owner')->create(['title' => 'Discovery call']);

        $response = $this->book($page);
        $booking = Booking::sole();
        $response->assertRedirect(route('book.manage', $booking->cancelToken));

        $this->assertSame('confirmed', $booking->status);
        $this->assertSame('grace@example.com', $booking->email);
        $this->assertSame('America/Los_Angeles', $booking->timezone);
        $this->assertSame('2026-12-15 09:00:00', $booking->getRawOriginal('startsAt'));
        $this->assertSame('2026-12-15 09:30:00', $booking->getRawOriginal('endsAt'));

        $room = MeetRoom::sole();
        $this->assertSame($owner->id, $room->usersId);
        $this->assertSame('Discovery call with Grace Hopper', $room->title);
        $this->assertSame('2026-12-15 09:00:00', $room->getRawOriginal('scheduledAt'));
        $this->assertSame(30, (int) $room->durationMinutes);
        $this->assertSame(['offsets' => [1440, 60], 'host' => true], $room->reminders);
        $this->assertSame($booking->id, (int) $room->bookingId);

        $registration = MeetRegistration::sole();
        $this->assertSame($room->id, (int) $registration->roomId);
        $this->assertSame('booking', $registration->source);
        $this->assertSame('America/Los_Angeles', $registration->timezone);
        $this->assertSame($registration->id, $booking->registrationId);

        $this->get(route('book.manage', $booking->cancelToken))
            ->assertOk()
            ->assertSee('Mon, Dec 14, 2026 · 5:00 PM (Los Angeles time)')
            ->assertSee('Tue, Dec 15, 2026 · 9:00 AM (Philippine time)')
            ->assertSee($registration->joinUrl())
            ->assertSee('Cancel this booking');

        Mail::assertSent(BookingConfirmedMail::class, fn (BookingConfirmedMail $mail) => $mail->hasTo('grace@example.com'));
        Mail::assertSent(BookingReceivedMail::class, fn (BookingReceivedMail $mail) => $mail->hasTo('host@example.com'));
    }

    public function test_the_e_mails_show_each_side_their_own_time(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $page = BookingPage::factory()->for($owner, 'owner')->create();
        $this->book($page);
        $booking = Booking::sole();

        (new BookingConfirmedMail($booking))->assertSeeInHtml('Mon, Dec 14, 2026 · 5:00 PM (Los Angeles time)');
        (new BookingReceivedMail($booking))->assertSeeInHtml('Tue, Dec 15, 2026 · 9:00 AM (Philippine time)');
        (new BookingConfirmedMail($booking))->assertSeeInHtml($booking->manageUrl());
    }

    public function test_the_booker_can_join_with_their_personal_link_and_add_it_to_their_calendar(): void
    {
        $page = BookingPage::factory()->create();
        $this->book($page);
        $booking = Booking::sole();

        $this->get($booking->registration->joinUrl())->assertOk();
        $this->get(route('book.ics', $booking->cancelToken))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->assertSee('DTSTART:20261215T010000Z', false)
            ->assertSee('DTEND:20261215T013000Z', false);
    }

    public function test_a_time_cannot_be_booked_twice(): void
    {
        $page = BookingPage::factory()->create();
        $this->book($page)->assertRedirect();

        $this->from(route('book.show', $page->slug))
            ->book($page, ['name' => 'Second Person', 'email' => 'second@example.com'])
            ->assertRedirect(route('book.show', $page->slug))
            ->assertSessionHasErrors(['start' => 'Sorry, that time was just taken. Please pick another one.']);

        $this->assertSame(1, Booking::count());
        $this->assertSame(1, MeetRoom::count());
    }

    public function test_times_off_the_hosts_hours_are_refused(): void
    {
        $page = BookingPage::factory()->create();

        $this->book($page, ['start' => CarbonImmutable::parse('2026-12-15 03:00', 'Asia/Manila')->getTimestampMs()])->assertSessionHasErrors('start');
        $this->book($page, ['start' => CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Manila')->getTimestampMs()])->assertSessionHasErrors('start');

        $this->assertSame(0, Booking::count());
    }

    public function test_the_form_asks_the_hosts_questions(): void
    {
        $page = BookingPage::factory()->create(['questions' => [
            'phone' => 'required',
            'fields' => [['id' => 'topic', 'label' => 'What would you like to talk about?', 'type' => 'text', 'required' => true, 'options' => []]],
        ]]);

        $this->get(route('book.show', $page->slug))->assertSee('What would you like to talk about?')->assertSee('Mobile number');
        $this->book($page, ['name' => ''])->assertSessionHasErrors(['name', 'phone', 'answers.topic']);
        $this->assertSame(0, Booking::count());

        $this->book($page, ['phone' => '0917 123 4567', 'answers' => ['topic' => 'Pricing']])->assertSessionHasNoErrors();
        $registration = MeetRegistration::sole();
        $this->assertSame('0917 123 4567', $registration->phone);
        $this->assertSame(['What would you like to talk about?' => 'Pricing'], $registration->answerList());
    }

    public function test_bots_filling_the_hidden_field_book_nothing(): void
    {
        $page = BookingPage::factory()->create();

        $this->book($page, ['website' => 'spam.example'])->assertRedirect(route('book.show', $page->slug));
        $this->assertSame(0, Booking::count());
    }

    public function test_the_thank_you_link_is_used_after_booking(): void
    {
        $page = BookingPage::factory()->create(['redirectUrl' => 'https://example.com/thanks']);

        $this->book($page)->assertRedirect('https://example.com/thanks');
        $this->assertSame(1, Booking::count());
    }

    public function test_the_booker_cancels_and_the_host_is_told(): void
    {
        $owner = User::factory()->onPlan('starter')->create(['email' => 'host@example.com']);
        $page = BookingPage::factory()->for($owner, 'owner')->create();
        $this->book($page);
        $booking = Booking::sole();

        $this->post(route('book.cancel', $booking->cancelToken))
            ->assertRedirect(route('book.manage', $booking->cancelToken))
            ->assertSessionHas('success');

        $booking->refresh();
        $this->assertSame('cancelled', $booking->status);
        $this->assertSame('guest', $booking->cancelledBy);
        $this->assertNotNull($booking->cancelledAt);
        $this->assertSame('deleted', MeetRoom::sole()->delete_status);
        $this->assertNotNull(MeetRegistration::sole()->cancelledAt);
        Mail::assertSent(BookingCancelledMail::class, fn (BookingCancelledMail $mail) => $mail->hasTo('host@example.com') && $mail->recipient === 'host');

        $this->get(route('book.manage', $booking->cancelToken))->assertOk()->assertSee('Booking cancelled')->assertSee('Book another time')->assertDontSee('Cancel this booking');
        $this->get(route('book.ics', $booking->cancelToken))->assertNotFound();
        $this->post(route('book.cancel', $booking->cancelToken))->assertSessionHas('error');

        // the time is free again
        $this->book($page, ['email' => 'next@example.com'])->assertSessionHasNoErrors();
        $this->assertSame(1, Booking::confirmed()->count());
    }

    public function test_the_host_cancels_and_the_booker_is_told(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $page = BookingPage::factory()->for($owner, 'owner')->create();
        $this->book($page);
        $booking = Booking::sole();

        $this->actingAs(User::factory()->onPlan('starter')->create())
            ->post(route('bookings.cancel', $booking->id))
            ->assertNotFound();

        $this->actingAs($owner)
            ->from(route('bookings.index'))
            ->post(route('bookings.cancel', $booking->id))
            ->assertRedirect(route('bookings.index'))
            ->assertSessionHas('success');

        $this->assertSame('host', $booking->fresh()->cancelledBy);
        $this->assertSame('deleted', MeetRoom::sole()->delete_status);
        Mail::assertSent(BookingCancelledMail::class, fn (BookingCancelledMail $mail) => $mail->hasTo('grace@example.com') && $mail->recipient === 'guest');

        $this->get(route('book.manage', $booking->cancelToken))->assertSee('was cancelled by the host');
    }

    public function test_deleting_the_booked_meeting_cancels_the_booking_and_editing_keeps_its_time(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $page = BookingPage::factory()->for($owner, 'owner')->create();
        $this->book($page);
        $booking = Booking::sole();
        $room = MeetRoom::sole();
        $bookedAt = $room->scheduledAt->copy();

        $this->actingAs($owner)->put(route('meetings.update', $room->id), [
            'title' => 'Website chat', 'date' => '2026-12-20', 'time' => '15:00', 'duration' => 60,
        ])->assertRedirect(route('meetings.index'));
        $this->assertSame('Website chat', $room->fresh()->title);
        $this->assertTrue($room->fresh()->scheduledAt->equalTo($bookedAt));

        $this->actingAs($owner)->delete(route('meetings.destroy', $room->id))
            ->assertRedirect(route('meetings.index'))
            ->assertSessionHas('success', 'Booking with Grace Hopper cancelled. We e-mailed them, and the time is free again.');

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame('host', $booking->fresh()->cancelledBy);
        $this->assertSame('deleted', $room->fresh()->delete_status);
        Mail::assertSent(BookingCancelledMail::class, fn (BookingCancelledMail $mail) => $mail->hasTo('grace@example.com'));
    }

    public function test_past_bookings_cannot_be_cancelled(): void
    {
        $page = BookingPage::factory()->create();
        $this->book($page);
        $booking = Booking::sole();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Asia/Manila'));

        $this->post(route('book.cancel', $booking->cancelToken))->assertSessionHas('error');
        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->get(route('book.manage', $booking->cancelToken))->assertSee('already taken place');
    }

    public function test_the_webhook_hears_about_bookings_and_cancellations(): void
    {
        $page = BookingPage::factory()->create(['webhookUrl' => 'https://hooks.example.com/meetly', 'webhookSecret' => 'test-secret']);
        $this->book($page);
        $booking = Booking::sole();

        Http::assertSent(function (HttpRequest $request) use ($page) {
            $body = $request->body();
            $timestamp = $request->header('X-Meetly-Timestamp')[0] ?? '';

            return $request->url() === 'https://hooks.example.com/meetly'
                && $request->header('X-Meetly-Event') === ['booking.created']
                && $request->header('X-Meetly-Signature') === ['sha256='.hash_hmac('sha256', $timestamp.'.'.$body, 'test-secret')]
                && $request['booking']['startsAt'] === '2026-12-15T01:00:00+00:00'
                && $request['booking']['hostTimezone'] === 'Asia/Manila'
                && $request['booking']['guestTimezone'] === 'America/Los_Angeles'
                && $request['booking']['page']['slug'] === $page->slug
                && $request['registration']['email'] === 'grace@example.com';
        });

        $this->post(route('book.cancel', $booking->cancelToken));

        Http::assertSent(fn (HttpRequest $request) => $request->header('X-Meetly-Event') === ['booking.cancelled']
            && $request['booking']['status'] === 'cancelled'
            && $request['booking']['cancelledBy'] === 'guest');
    }

    public function test_a_page_switched_off_or_of_an_account_on_hold_takes_no_bookings(): void
    {
        $onHold = BookingPage::factory()->for(User::factory()->suspended()->create(), 'owner')->create();
        $paused = BookingPage::factory()->create(['isActive' => false]);
        $deleted = BookingPage::factory()->create(['delete_status' => 'deleted']);

        foreach ([$onHold, $paused, $deleted] as $page) {
            $this->get(route('book.show', $page->slug))->assertNotFound()->assertSee('isn’t taking bookings right now');
            $this->book($page)->assertNotFound();
        }
        $this->get(route('book.show', 'no-such-page'))->assertNotFound();

        $this->assertSame(0, Booking::count());
        $this->assertSame(0, MeetRoom::count());
        Mail::assertNothingSent();
    }

    public function test_an_unknown_manage_link_is_not_found(): void
    {
        $this->get(route('book.manage', str_repeat('a', 40)))->assertNotFound();
        $this->post(route('book.cancel', str_repeat('a', 40)))->assertNotFound();
    }
}
