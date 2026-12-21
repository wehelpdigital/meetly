<?php

namespace Tests\Feature\Bookings;

use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Bookings\BookingSlots;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The times a booking page offers: the host's weekly hours in the host's
 * time zone (handed out as UTC instants), the notice and how far ahead, and
 * the host's other bookings and scheduled meetings with the page's break.
 * "Now" is Monday Dec 14, 2026, 6:00 AM Philippine time.
 */
class BookingSlotsTest extends TestCase
{
    use RefreshDatabase;

    private BookingSlots $slots;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-14 06:00', 'Asia/Manila'));
        $this->slots = app(BookingSlots::class);
    }

    /** @return list<string> the offered starts as "H:i" in $tz */
    private function times(BookingPage $page, string $from, ?string $to = null, string $tz = 'Asia/Manila'): array
    {
        return array_map(fn (CarbonImmutable $t) => $t->timezone($tz)->format('H:i'), $this->slots->between($page, $from, $to ?? $from));
    }

    private function bookedAt(BookingPage $page, string $manilaStart, int $minutes = 30, string $status = 'confirmed'): Booking
    {
        $start = CarbonImmutable::parse($manilaStart, 'Asia/Manila');

        return Booking::create([
            'bookingPageId' => $page->id,
            'usersId' => $page->usersId,
            'name' => 'Ana Reyes',
            'email' => 'ana@example.com',
            'startsAt' => $start,
            'endsAt' => $start->addMinutes($minutes),
            'status' => $status,
            'cancelToken' => Str::random(40),
        ]);
    }

    public function test_weekday_hours_are_offered_every_30_minutes_in_the_hosts_time_zone(): void
    {
        $page = BookingPage::factory()->create();

        $slots = $this->slots->between($page, '2026-12-14', '2026-12-14');

        $this->assertCount(16, $slots);
        $this->assertSame('2026-12-14T01:00:00+00:00', $slots[0]->toIso8601String());
        $this->assertSame('16:30', $slots[15]->timezone('Asia/Manila')->format('H:i'));
        $this->assertSame([], $this->times($page, '2026-12-19', '2026-12-20'), 'weekends are off by default');
    }

    public function test_a_host_in_another_time_zone_offers_their_own_hours(): void
    {
        $page = BookingPage::factory()->create(['timezone' => 'America/New_York']);

        $times = $this->times($page, '2026-12-15', tz: 'America/New_York');

        $this->assertSame('09:00', $times[0]);
        $this->assertSame('16:30', end($times));
        $this->assertSame('22:00', $this->times($page, '2026-12-15')[0], '9 AM in New York is 10 PM in Manila');
    }

    public function test_short_meetings_use_a_15_minute_grid_and_end_within_the_hours(): void
    {
        $page = BookingPage::factory()->openDaily('09:00', '10:00')->create(['durationMinutes' => 15]);
        $this->assertSame(['09:00', '09:15', '09:30', '09:45'], $this->times($page, '2026-12-15'));

        $page->forceFill(['durationMinutes' => 45])->save();
        $this->assertSame(['09:00'], $this->times($page, '2026-12-15'));
    }

    public function test_two_ranges_in_a_day(): void
    {
        $page = BookingPage::factory()->create([
            'durationMinutes' => 60,
            'availability' => ['tue' => ['on' => true, 'ranges' => [['09:00', '11:00'], ['14:00', '15:00']]]],
        ]);

        $this->assertSame(['09:00', '09:30', '10:00', '14:00'], $this->times($page, '2026-12-15'));
        $this->assertSame([], $this->times($page, '2026-12-14'), 'days missing from the availability are off');
    }

    public function test_the_notice_and_how_far_ahead_are_kept(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:10', 'Asia/Manila'));
        $page = BookingPage::factory()->create(['minNoticeMinutes' => 240, 'maxDaysAhead' => 7]);

        $this->assertSame('14:30', $this->times($page, '2026-12-14')[0]);
        $this->assertSame([], $this->times($page, '2026-12-01', '2026-12-13'), 'nothing in the past');
        $this->assertNotEmpty($this->times($page, '2026-12-21'));
        $this->assertSame([], $this->times($page, '2026-12-22', '2027-01-31'), 'nothing past a week ahead');
    }

    public function test_the_hosts_bookings_and_meetings_block_times_with_the_break_around_them(): void
    {
        $page = BookingPage::factory()->create(['bufferMinutes' => 15]);
        $other = BookingPage::factory()->create(['usersId' => $page->usersId]);
        $this->bookedAt($other, '2026-12-15 10:00');
        $this->bookedAt($page, '2026-12-15 11:30', status: 'cancelled');
        MeetRoom::create([
            'usersId' => $page->usersId,
            'code' => MeetRoom::newCode(),
            'title' => 'Team sync',
            'mode' => 'meeting',
            'engine' => 'p2p',
            'status' => 'idle',
            'scheduledAt' => CarbonImmutable::parse('2026-12-15 14:00', 'Asia/Manila'),
            'durationMinutes' => 60,
            'delete_status' => 'active',
        ]);
        $strangersBooking = BookingPage::factory()->create();
        $this->bookedAt($strangersBooking, '2026-12-15 16:00');

        $times = $this->times($page, '2026-12-15');

        $this->assertContains('09:00', $times);
        $this->assertNotContains('09:30', $times, 'its break runs into the 10:00 booking');
        $this->assertNotContains('10:00', $times);
        $this->assertNotContains('10:30', $times, 'the break after the 10:00 booking');
        $this->assertContains('11:00', $times);
        $this->assertContains('11:30', $times, 'a cancelled booking frees its time');
        $this->assertNotContains('13:30', $times);
        $this->assertNotContains('14:00', $times);
        $this->assertNotContains('14:30', $times);
        $this->assertNotContains('15:00', $times, 'the break after the meeting');
        $this->assertContains('15:30', $times);
        $this->assertContains('16:00', $times, 'another host\'s bookings don\'t count');
    }

    public function test_is_available_checks_one_exact_start(): void
    {
        $page = BookingPage::factory()->create();

        $this->assertTrue($this->slots->isAvailable($page, CarbonImmutable::parse('2026-12-15 09:00', 'Asia/Manila')));
        $this->assertFalse($this->slots->isAvailable($page, CarbonImmutable::parse('2026-12-15 09:10', 'Asia/Manila')), 'off the grid');
        $this->assertFalse($this->slots->isAvailable($page, CarbonImmutable::parse('2026-12-15 17:00', 'Asia/Manila')), 'after hours');

        $this->bookedAt($page, '2026-12-15 09:00');
        $this->assertFalse($this->slots->isAvailable($page, CarbonImmutable::parse('2026-12-15 09:00', 'Asia/Manila')));
    }

    public function test_the_slots_endpoint_hands_out_utc_milliseconds(): void
    {
        $page = BookingPage::factory()->create();

        $response = $this->getJson(route('book.slots', ['slug' => $page->slug, 'from' => '2026-12-14', 'to' => '2026-12-14']))
            ->assertOk()
            ->assertJsonPath('timezone', 'Asia/Manila')
            ->assertJsonPath('duration', 30);

        $this->assertSame(CarbonImmutable::parse('2026-12-14 09:00', 'Asia/Manila')->getTimestampMs(), $response->json('slots.0'));
        $this->assertCount(16, $response->json('slots'));
        $this->getJson(route('book.slots', ['slug' => $page->slug, 'from' => 'soon']))->assertUnprocessable();
    }

    public function test_a_closed_page_offers_nothing(): void
    {
        $onHold = BookingPage::factory()->create(['usersId' => User::factory()->suspended()->create()->id]);
        $paused = BookingPage::factory()->create(['isActive' => false]);

        $this->getJson(route('book.slots', ['slug' => $onHold->slug, 'from' => '2026-12-14', 'to' => '2026-12-14']))->assertNotFound();
        $this->getJson(route('book.slots', ['slug' => $paused->slug, 'from' => '2026-12-14', 'to' => '2026-12-14']))->assertNotFound();
    }
}
