<?php

namespace Tests\Feature\Bookings;

use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\User;
use App\Support\LiveList;
use App\Support\PublicUrl;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The host's side of booking pages (paid plans): Free accounts see what they
 * do and an upgrade button; Starter accounts make pages (link from the title,
 * weekly hours, reminders, questions, webhook), edit and delete them, and see
 * upcoming bookings in their own time with the booker's time beside it.
 */
class BookingPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PublicUrl::resolveUsing(fn () => ['93.184.216.34']);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 06:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        PublicUrl::resolveUsing(null);
        parent::tearDown();
    }

    /** @return array<string, mixed> the form as the browser sends it */
    private function form(array $overrides = []): array
    {
        $availability = [];
        foreach (array_keys(BookingPage::DAYS) as $day) {
            $availability[$day] = ['start' => '09:00', 'end' => '17:00'] + (in_array($day, ['sat', 'sun'], true) ? [] : ['on' => '1']);
        }

        return array_replace([
            'title' => '30-minute consultation',
            'slug' => '',
            'description' => 'Let’s talk about your project.',
            'durationMinutes' => 30,
            'timezone' => 'Asia/Manila',
            'availability' => $availability,
            'bufferMinutes' => 10,
            'minNoticeMinutes' => 240,
            'maxDaysAhead' => 30,
            'reminders' => [1440, 60],
            'phone' => 'optional',
            'fields' => [['id' => '', 'label' => 'Company', 'type' => 'text', 'required' => '1']],
            'redirectUrl' => '',
            'webhookUrl' => '',
            'isActive' => '1',
        ], $overrides);
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->get(route('bookings.index'))->assertRedirect(route('login'));
    }

    public function test_a_free_account_makes_booking_pages_too(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('bookings.index'))->assertOk()->assertDontSee('Upgrade to Starter');
        $this->get(route('bookings.create'))->assertOk();
        $this->post(route('bookings.store'), $this->form())->assertSessionHasNoErrors();

        $this->assertSame($user->id, (int) BookingPage::sole()->usersId);
    }

    public function test_suspended_accounts_cannot_change_pages(): void
    {
        $user = User::factory()->onPlan('starter')->suspended()->create();

        $this->actingAs($user)->post(route('bookings.store'), $this->form())->assertRedirect(route('bookings.index'))->assertSessionHas('error');
        $this->assertSame(0, BookingPage::count());
    }

    public function test_a_starter_account_makes_a_booking_page(): void
    {
        $user = User::factory()->onPlan('starter')->create();

        $this->actingAs($user)->get(route('bookings.create'))->assertOk()->assertSee('Monday')->assertSee('Asia/Manila', false);
        $this->post(route('bookings.store'), $this->form())->assertRedirect(route('bookings.index'))->assertSessionHas('success');

        $page = BookingPage::sole();
        $this->assertSame($user->id, $page->usersId);
        $this->assertSame('30-minute-consultation', $page->slug);
        $this->assertSame(10, $page->bufferMinutes);
        $this->assertSame(240, $page->minNoticeMinutes);
        $this->assertSame([1440, 60], $page->reminderOffsets());
        $this->assertTrue($page->isActive);
        $this->assertSame(['on' => true, 'ranges' => [['09:00', '17:00']]], $page->availabilityArray()['mon']);
        $this->assertFalse($page->availabilityArray()['sat']['on']);
        $this->assertSame('optional', $page->form()['phone']);
        $this->assertSame('Company', $page->form()['fields'][0]['label']);
        $this->assertTrue($page->form()['fields'][0]['required']);

        $this->get(route('bookings.index'))->assertOk()->assertSee('30-minute consultation')->assertSee($page->publicUrl());
        $this->get(route('book.show', $page->slug))->assertOk()->assertSee('Company');
    }

    public function test_a_second_page_with_the_same_title_gets_its_own_link(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $this->actingAs($user)->post(route('bookings.store'), $this->form());
        $this->post(route('bookings.store'), $this->form());

        $this->assertSame(['30-minute-consultation', '30-minute-consultation-2'], BookingPage::orderBy('id')->pluck('slug')->all());
    }

    public function test_a_typed_link_is_checked(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        BookingPage::factory()->create(['slug' => 'taken-link']);

        $this->actingAs($user)->post(route('bookings.store'), $this->form(['slug' => 'taken-link']))->assertSessionHasErrors(['slug' => 'That link is taken. Try another one.']);
        $this->post(route('bookings.store'), $this->form(['slug' => 'manage']))->assertSessionHasErrors('slug');
        $this->post(route('bookings.store'), $this->form(['slug' => 'My Clinic Call']))->assertSessionHasNoErrors();

        $this->assertSame('my-clinic-call', BookingPage::where('usersId', $user->id)->sole()->slug);
    }

    public function test_at_least_one_day_and_a_real_time_zone(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $closed = array_map(fn () => ['start' => '09:00', 'end' => '17:00'], BookingPage::DAYS);

        $this->actingAs($user)->post(route('bookings.store'), $this->form(['availability' => $closed]))->assertSessionHasErrors('availability');
        $this->post(route('bookings.store'), $this->form(['timezone' => 'Mars/Olympus']))->assertSessionHasErrors('timezone');
        $this->post(route('bookings.store'), $this->form(['durationMinutes' => 25]))->assertSessionHasErrors('durationMinutes');

        $this->assertSame(0, BookingPage::count());
    }

    public function test_a_webhook_gets_a_secret_and_must_be_public_https(): void
    {
        $user = User::factory()->onPlan('starter')->create();

        $this->actingAs($user)->post(route('bookings.store'), $this->form(['webhookUrl' => 'http://hooks.example.com/meetly']))->assertSessionHasErrors('webhookUrl');
        $this->post(route('bookings.store'), $this->form(['webhookUrl' => 'https://hooks.example.com/meetly']))->assertSessionHasNoErrors();

        $page = BookingPage::sole();
        $this->assertSame('https://hooks.example.com/meetly', $page->webhookUrl);
        $this->assertSame(40, strlen((string) $page->webhookSecret));
    }

    public function test_the_owner_edits_and_deletes_a_page(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $page = BookingPage::factory()->for($user, 'owner')->create();

        $this->actingAs($user)->get(route('bookings.edit', $page->id))->assertOk()->assertSee($page->title);
        $this->put(route('bookings.update', $page->id), $this->form(['title' => 'Strategy session', 'slug' => $page->slug, 'timezone' => 'Asia/Dubai', 'durationMinutes' => 60]))
            ->assertRedirect(route('bookings.index'));

        $page->refresh();
        $this->assertSame('Strategy session', $page->title);
        $this->assertSame('Asia/Dubai', $page->zone());
        $this->assertSame(60, $page->durationMinutes);

        $this->delete(route('bookings.destroy', $page->id))->assertRedirect(route('bookings.index'));
        $this->assertSame('deleted', $page->fresh()->delete_status);
        $this->get(route('book.show', $page->slug))->assertNotFound();
    }

    public function test_other_peoples_pages_are_not_found(): void
    {
        $page = BookingPage::factory()->create();

        $this->actingAs(User::factory()->onPlan('starter')->create());
        $this->get(route('bookings.edit', $page->id))->assertNotFound();
        $this->put(route('bookings.update', $page->id), $this->form())->assertNotFound();
        $this->delete(route('bookings.destroy', $page->id))->assertNotFound();
        $this->assertSame('active', $page->fresh()->delete_status);
    }

    public function test_upcoming_bookings_show_in_the_hosts_time_with_the_bookers_beside_it(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $page = BookingPage::factory()->for($user, 'owner')->create(['title' => 'Discovery call']);
        $start = CarbonImmutable::parse('2026-12-15 09:00', 'Asia/Manila');
        Booking::create([
            'bookingPageId' => $page->id,
            'usersId' => $user->id,
            'name' => 'Grace Hopper',
            'email' => 'grace@example.com',
            'notes' => 'About the website.',
            'startsAt' => $start,
            'endsAt' => $start->addMinutes(30),
            'timezone' => 'America/Los_Angeles',
            'status' => 'confirmed',
            'cancelToken' => Str::random(40),
        ]);

        $this->actingAs($user)->get(route('bookings.index'))
            ->assertOk()
            ->assertSee('Grace Hopper')
            ->assertSee('Tomorrow')
            ->assertSee('9:00 AM – 9:30 AM')
            ->assertSee('Mon, Dec 14, 2026 · 5:00 PM (Los Angeles time)')
            ->assertSee('About the website.');
    }

    public function test_upcoming_bookings_come_ten_a_page_and_are_searched_by_name_email_or_page(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $discovery = BookingPage::factory()->for($user, 'owner')->create(['title' => 'Discovery call']);
        $coaching = BookingPage::factory()->for($user, 'owner')->create(['title' => 'Coaching session']);
        $book = fn (BookingPage $page, string $name, int $hours) => Booking::create([
            'bookingPageId' => $page->id,
            'usersId' => $user->id,
            'name' => $name,
            'email' => Str::slug($name).'@example.com',
            'startsAt' => now()->addHours($hours),
            'endsAt' => now()->addHours($hours)->addMinutes(30),
            'timezone' => 'Asia/Manila',
            'status' => 'confirmed',
            'cancelToken' => Str::random(40),
        ]);
        foreach (range(1, 11) as $n) {
            $book($discovery, 'Client '.$n, $n);
        }
        $book($coaching, 'Grace Hopper', 20);

        $this->actingAs($user)->get(route('bookings.index'))
            ->assertOk()
            ->assertSee('Client 10')
            ->assertDontSee('Client 11')
            ->assertSee('1–10 of 12 upcoming bookings')
            ->assertSee('11 upcoming'); // the page's own count is of all its bookings, not of this page of them
        $this->get(route('bookings.index', ['page' => 2]))->assertOk()->assertSee('Client 11')->assertSee('Grace Hopper')->assertDontSee('Client 10');

        $this->get(route('bookings.index', ['q' => 'coaching']), [LiveList::HEADER => 'bookings'])
            ->assertOk()
            ->assertHeader(LiveList::HEADER, 'bookings')
            ->assertSee('Grace Hopper')
            ->assertDontSee('Client 1');
        $this->get(route('bookings.index', ['q' => 'grace-hopper@']))->assertOk()->assertSee('Grace Hopper')->assertDontSee('Client 2');
        $this->get(route('bookings.index', ['q' => 'nobody']))->assertOk()->assertSee('No upcoming bookings match “nobody”');
    }

    public function test_an_account_on_hold_keeps_its_pages_but_they_stop_taking_bookings(): void
    {
        $user = User::factory()->suspended()->create();
        $page = BookingPage::factory()->for($user, 'owner')->create(['title' => 'Discovery call']);

        $this->actingAs($user)->get(route('bookings.index'))->assertOk()->assertSee('Discovery call');
        $this->get(route('book.show', $page->slug))->assertNotFound();
    }
}
