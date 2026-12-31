<?php

namespace Tests\Feature\Bookings;

use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\CalendarLink;
use App\Models\CloudApp;
use App\Models\User;
use App\Services\Bookings\BookingSlots;
use App\Services\Calendar\GoogleCalendar;
use App\Support\PublicUrl;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A host's Google Calendar on their booking pages: connecting through LemonJuice's Google project (free/busy, and
 * events when Google allows it), pages skipping the busy times (cached, read afresh when someone books), each
 * booking added to the main calendar and taken off when cancelled, Google's problems shown in Bookings without
 * breaking the page, the switches, disconnecting, and a connection made through an older project no longer
 * counting. Google is faked. "Now" is Monday Dec 14, 2026, 6:00 AM Philippine time.
 */
class GoogleCalendarTest extends TestCase
{
    use RefreshDatabase;

    /** What the fake Google Calendar says is busy (RFC 3339 pairs). @var list<array{start: string, end: string}> */
    private array $googleBusy = [];

    /** The fake free/busy answer's status and error reason, when it fails. @var array{0: int, 1: string}|null */
    private ?array $googleFails = null;

    /** The fake token endpoint's answer. @var array<string, mixed> */
    private array $tokenAnswer = [];

    private CloudApp $project;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutDefer();
        PublicUrl::resolveUsing(fn () => ['93.184.216.34']);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 06:00', 'Asia/Manila'));
        $this->project = CloudApp::factory()->create();
        $this->tokenAnswer = [
            'access_token' => 'ya29.new',
            'refresh_token' => '1//kept',
            'expires_in' => 3599,
            'scope' => 'openid https://www.googleapis.com/auth/userinfo.email '.GoogleCalendar::FREEBUSY.' '.GoogleCalendar::EVENTS,
            'id_token' => 'x.'.rtrim(strtr(base64_encode((string) json_encode(['email' => 'host@gmail.com'])), '+/', '-_'), '=').'.y',
        ];
        Http::fake(fn (HttpRequest $request) => $this->google($request));
    }

    protected function tearDown(): void
    {
        PublicUrl::resolveUsing(null);
        parent::tearDown();
    }

    /** The fake Google: token, revoke, free/busy, events. */
    private function google(HttpRequest $request): PromiseInterface
    {
        $url = $request->url();

        return match (true) {
            str_starts_with($url, 'https://oauth2.googleapis.com/token') => Http::response($this->tokenAnswer),
            str_starts_with($url, 'https://oauth2.googleapis.com/revoke') => Http::response([]),
            str_starts_with($url, 'https://www.googleapis.com/calendar/v3/freeBusy') => $this->googleFails
                ? Http::response(['error' => ['code' => $this->googleFails[0], 'errors' => [['reason' => $this->googleFails[1]]]]], $this->googleFails[0])
                : Http::response(['calendars' => ['primary' => ['busy' => $this->googleBusy]]]),
            str_starts_with($url, 'https://www.googleapis.com/calendar/v3/calendars/primary/events') && $request->method() === 'POST' => Http::response(['id' => 'evt123']),
            str_starts_with($url, 'https://www.googleapis.com/calendar/v3/calendars/primary/events/') && $request->method() === 'DELETE' => Http::response(null, 204),
            default => Http::response([], 404),
        };
    }

    private function sentTo(string $start, string $method = 'POST'): int
    {
        return Http::recorded(fn (HttpRequest $r) => $r->method() === $method && str_starts_with($r->url(), $start))->count();
    }

    private function host(): User
    {
        return User::factory()->onPlan('starter')->create();
    }

    private function connected(User $host, array $state = []): CalendarLink
    {
        return CalendarLink::factory()->for($host)->create($state + ['client_id' => $this->project->client_id]);
    }

    /** The page's offered starts on Tuesday Dec 15, as "H:i" Philippine time. @return list<string> */
    private function tuesdayTimes(BookingPage $page): array
    {
        return array_map(fn (CarbonImmutable $t) => $t->timezone('Asia/Manila')->format('H:i'), app(BookingSlots::class)->between($page, '2026-12-15', '2026-12-15'));
    }

    private function book(BookingPage $page, string $manilaTime = '2026-12-15 09:00'): TestResponse
    {
        return $this->post(route('book.store', $page->slug), [
            'start' => CarbonImmutable::parse($manilaTime, 'Asia/Manila')->getTimestampMs(),
            'tz' => 'America/Los_Angeles',
            'name' => 'Grace Hopper',
            'email' => 'grace@example.com',
            'notes' => 'About the website.',
        ]);
    }

    public function test_connecting_sends_the_host_to_google_asking_for_free_busy_and_their_events(): void
    {
        $response = $this->actingAs($this->host())->get(route('bookings.calendar.connect'))->assertRedirect();

        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($this->project->client_id, $query['client_id']);
        $this->assertSame(route('bookings.calendar.callback'), $query['redirect_uri']);
        $this->assertSame('offline', $query['access_type']);
        $this->assertEqualsCanonicalizing(['openid', 'email', GoogleCalendar::FREEBUSY, GoogleCalendar::EVENTS], explode(' ', $query['scope']));
        $this->assertSame(session('calendar.state'), $query['state']);
    }

    public function test_the_callback_saves_the_calendar_with_its_tokens_encrypted(): void
    {
        $host = $this->host();

        $this->actingAs($host)->withSession(['calendar.state' => 'state-1'])
            ->get(route('bookings.calendar.callback', ['state' => 'state-1', 'code' => 'code-1']))
            ->assertRedirect(route('bookings.index').'#calendar')
            ->assertSessionHas('success', 'Connected Google Calendar (host@gmail.com). Your booking pages now skip the times you are busy, and new bookings go into your calendar.');

        $link = CalendarLink::sole();
        $this->assertTrue($link->user->is($host));
        $this->assertSame('host@gmail.com', $link->account_email);
        $this->assertSame($this->project->client_id, $link->client_id);
        $this->assertTrue($link->addsEvents());
        $this->assertSame('1//kept', $link->refresh_token);
        $this->assertStringNotContainsString('1//kept', (string) DB::table('calendar_links')->value('refresh_token'));
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://oauth2.googleapis.com/token'
            && $r['grant_type'] === 'authorization_code' && $r['code'] === 'code-1' && $r['redirect_uri'] === route('bookings.calendar.callback'));
    }

    public function test_a_wrong_state_a_missing_permission_or_no_lasting_access_connects_nothing(): void
    {
        $host = $this->host();

        $this->actingAs($host)->withSession(['calendar.state' => 'state-1'])
            ->get(route('bookings.calendar.callback', ['state' => 'someone-else', 'code' => 'code-1']))
            ->assertSessionHas('error', 'That sign-in took too long or was started elsewhere. Press Connect again.');
        $this->assertSame(0, $this->sentTo('https://oauth2.googleapis.com/token'));

        $this->tokenAnswer['scope'] = 'openid '.GoogleCalendar::EVENTS;
        $this->withSession(['calendar.state' => 'state-2'])
            ->get(route('bookings.calendar.callback', ['state' => 'state-2', 'code' => 'code-2']))
            ->assertSessionHas('error', 'LemonJuice needs to see when your calendar is busy. Connect again and tick that box.');

        $this->tokenAnswer['scope'] = GoogleCalendar::FREEBUSY;
        unset($this->tokenAnswer['refresh_token']);
        $this->withSession(['calendar.state' => 'state-3'])
            ->get(route('bookings.calendar.callback', ['state' => 'state-3', 'code' => 'code-3']))
            ->assertSessionHas('error', 'Google did not give lasting access. Connect again and allow what it asks.');

        $this->assertSame(0, CalendarLink::count());
    }

    public function test_with_only_the_free_busy_permission_bookings_are_not_added(): void
    {
        $this->tokenAnswer['scope'] = 'openid '.GoogleCalendar::FREEBUSY;
        $host = $this->host();
        $page = BookingPage::factory()->for($host, 'owner')->create();

        $this->actingAs($host)->withSession(['calendar.state' => 'state-1'])
            ->get(route('bookings.calendar.callback', ['state' => 'state-1', 'code' => 'code-1']))
            ->assertSessionHas('success', 'Connected Google Calendar (host@gmail.com). Your booking pages now skip the times you are busy. Bookings are not added to it: Google was not allowed to.');
        $this->assertFalse(CalendarLink::sole()->can_add_events);

        $this->book($page)->assertRedirect();

        $this->assertNull(Booking::sole()->calendarEventId);
        $this->assertSame(0, $this->sentTo('https://www.googleapis.com/calendar/v3/calendars/primary/events'));
    }

    public function test_booking_pages_skip_the_busy_times_and_read_them_again_only_after_a_while(): void
    {
        $host = $this->host();
        $page = BookingPage::factory()->for($host, 'owner')->create();
        $this->connected($host);
        // 10:00–11:00 AM Philippine time
        $this->googleBusy = [['start' => '2026-12-15T02:00:00Z', 'end' => '2026-12-15T03:00:00Z']];

        $times = $this->tuesdayTimes($page);

        $this->assertContains('09:30', $times);
        $this->assertNotContains('10:00', $times);
        $this->assertNotContains('10:30', $times);
        $this->assertContains('11:00', $times);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/freeBusy') && $r['items'] === [['id' => 'primary']] && $r->hasHeader('Authorization', 'Bearer ya29.access'));

        $this->tuesdayTimes($page);
        $this->assertSame(1, $this->sentTo('https://www.googleapis.com/calendar/v3/freeBusy'));

        $this->travel(3)->minutes();
        $this->tuesdayTimes($page);
        $this->assertSame(2, $this->sentTo('https://www.googleapis.com/calendar/v3/freeBusy'));
    }

    public function test_booking_reads_the_calendar_afresh_and_refuses_a_time_that_just_became_busy(): void
    {
        $host = $this->host();
        $page = BookingPage::factory()->for($host, 'owner')->create();
        $this->connected($host);
        $this->assertContains('09:00', $this->tuesdayTimes($page));

        // 9:00–9:30 AM Philippine time, added in Google a moment later
        $this->googleBusy = [['start' => '2026-12-15T01:00:00Z', 'end' => '2026-12-15T01:30:00Z']];

        $this->from(route('book.show', $page->slug))->book($page)
            ->assertRedirect(route('book.show', $page->slug))
            ->assertSessionHasErrors(['start' => 'Sorry, that time was just taken. Please pick another one.']);
        $this->assertSame(0, Booking::count());
    }

    public function test_a_booking_goes_into_the_calendar_and_comes_off_when_cancelled(): void
    {
        $host = $this->host();
        $page = BookingPage::factory()->for($host, 'owner')->create(['title' => 'Dental consult']);
        $this->connected($host);

        $this->book($page)->assertRedirect();

        $booking = Booking::sole();
        $this->assertSame('evt123', $booking->calendarEventId);
        Http::assertSent(function (HttpRequest $r) use ($booking) {
            return $r->method() === 'POST' && $r->url() === 'https://www.googleapis.com/calendar/v3/calendars/primary/events?sendUpdates=none'
                && $r['summary'] === 'Dental consult with Grace Hopper'
                && str_contains($r['description'], 'With: Grace Hopper <grace@example.com>')
                && str_contains($r['description'], 'Notes: About the website.')
                && $r['location'] === $booking->room->joinUrl()
                && $r['start'] === ['dateTime' => '2026-12-15T09:00:00+08:00', 'timeZone' => 'Asia/Manila']
                && $r['end'] === ['dateTime' => '2026-12-15T09:30:00+08:00', 'timeZone' => 'Asia/Manila'];
        });

        $this->post(route('book.cancel', $booking->cancelToken))->assertRedirect(route('book.manage', $booking->cancelToken));

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && $r->url() === 'https://www.googleapis.com/calendar/v3/calendars/primary/events/evt123?sendUpdates=none');
        $this->assertNull($booking->fresh()->calendarEventId);
    }

    public function test_when_google_fails_the_page_still_offers_times_and_bookings_shows_why(): void
    {
        $host = $this->host();
        $page = BookingPage::factory()->for($host, 'owner')->create();
        $link = $this->connected($host);
        $this->googleFails = [403, 'accessNotConfigured'];

        $this->assertCount(16, $this->tuesdayTimes($page));

        $message = 'Google Calendar is not switched on at LemonJuice yet. Please tell us through Help & support.';
        $this->assertSame($message, $link->fresh()->last_error);
        $this->actingAs($host)->get(route('bookings.index'))->assertOk()->assertSee($message);

        $this->googleFails = null;
        $this->travel(2)->minutes();
        $this->tuesdayTimes($page);
        $this->assertNull($link->fresh()->last_error);
    }

    public function test_an_access_token_that_ran_out_is_renewed(): void
    {
        $host = $this->host();
        $page = BookingPage::factory()->for($host, 'owner')->create();
        $link = $this->connected($host, ['token_expires_at' => now()->subMinute()]);

        $this->tuesdayTimes($page);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://oauth2.googleapis.com/token' && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === '1//refresh');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/freeBusy') && $r->hasHeader('Authorization', 'Bearer ya29.new'));
        $this->assertSame('ya29.new', $link->fresh()->access_token);
    }

    public function test_the_host_switches_both_off_and_then_disconnects(): void
    {
        $host = $this->host();
        $page = BookingPage::factory()->for($host, 'owner')->create();
        $link = $this->connected($host);

        $this->actingAs($host)->put(route('bookings.calendar.update'), ['check_busy' => '0', 'add_events' => '0'])
            ->assertRedirect(route('bookings.index').'#calendar');
        $this->assertFalse($link->fresh()->check_busy);
        $this->assertFalse($link->fresh()->add_events);

        $this->googleBusy = [['start' => '2026-12-15T01:00:00Z', 'end' => '2026-12-15T09:00:00Z']];
        $this->assertCount(16, $this->tuesdayTimes($page));
        $this->book($page)->assertRedirect();
        $this->assertSame(0, $this->sentTo('https://www.googleapis.com/calendar/v3/'));

        $this->delete(route('bookings.calendar.destroy'))->assertRedirect(route('bookings.index').'#calendar');

        $this->assertSame(0, CalendarLink::count());
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://oauth2.googleapis.com/revoke' && $r['token'] === '1//refresh');
    }

    public function test_hosts_change_only_their_own_calendar(): void
    {
        $owner = $this->host();
        $link = $this->connected($owner);

        $this->actingAs($this->host())->put(route('bookings.calendar.update'), ['check_busy' => '0'])->assertSessionHas('error', 'Connect Google Calendar first.');
        $this->delete(route('bookings.calendar.destroy'));

        $this->assertTrue($link->fresh()->check_busy);
        $this->assertSame(0, $this->sentTo('https://oauth2.googleapis.com/revoke'));
    }

    public function test_a_connection_through_an_older_google_project_no_longer_counts(): void
    {
        $host = $this->host();
        $page = BookingPage::factory()->for($host, 'owner')->create();
        $this->connected($host, ['client_id' => 'an-older-project']);
        $this->googleBusy = [['start' => '2026-12-15T01:00:00Z', 'end' => '2026-12-15T09:00:00Z']];

        $this->assertCount(16, $this->tuesdayTimes($page));

        $this->assertSame(0, $this->sentTo('https://www.googleapis.com/calendar/v3/'));
        $this->actingAs($host)->get(route('bookings.index'))->assertSee('Connect Google Calendar')->assertDontSee('Google Calendar connected');
    }

    public function test_bookings_offers_connecting_only_once_an_admin_set_up_google(): void
    {
        $host = $this->host();
        $this->actingAs($host)->get(route('bookings.index'))->assertOk()->assertSee('Connect Google Calendar');

        $this->project->delete();

        $this->get(route('bookings.index'))->assertOk()->assertDontSee('Connect Google Calendar');
        $this->get(route('bookings.calendar.connect'))->assertSessionHas('error', 'Google Calendar is not available yet.');
    }

    public function test_an_account_on_hold_cannot_connect(): void
    {
        $this->actingAs(User::factory()->suspended()->create())->get(route('bookings.calendar.connect'))
            ->assertRedirect(route('bookings.index').'#calendar')
            ->assertSessionHas('error');
    }

    public function test_the_admin_page_shows_the_calendar_steps_and_the_address_to_paste(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.cloud.index'))->assertOk()
            ->assertSee('Google Calendar for booking pages')
            ->assertSee(route('bookings.calendar.callback'))
            ->assertSee(GoogleCalendar::FREEBUSY)
            ->assertSee(GoogleCalendar::EVENTS);
    }
}
