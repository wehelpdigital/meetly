<?php

namespace Tests\Feature\Meet;

use App\Mail\MeetReminderMail;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * meet:reminders: a reminder goes to every registrant once its moment has
 * passed, never twice, one e-mail per person per run (the latest due); people
 * who registered after a reminder's moment skip it; the host gets them when
 * the room asks (booked meetings); Free owners' rooms and meetings with no
 * date send nothing.
 */
class MeetRemindersTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        MeetRooms::flush();
    }

    private function registrant(MeetRoom $room, string $email, ?string $registeredAt = null): MeetRegistration
    {
        $registration = MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Guest', 'email' => $email, 'timezone' => 'America/New_York']);
        if ($registeredAt) {
            $registration->forceFill(['created_at' => $registeredAt])->save();
        }

        return $registration;
    }

    public function test_due_reminders_go_out_once(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create(), [
            'scheduledAt' => now()->addMinutes(50),
            'reminders' => ['offsets' => [1440, 60], 'host' => false],
        ]);
        $early = $this->registrant($room, 'early@example.com', now()->subDays(3)->toDateTimeString());
        $late = $this->registrant($room, 'late@example.com', now()->subMinutes(5)->toDateTimeString());

        $this->artisan('meet:reminders')->assertSuccessful();

        // the 1-day one is past for both; the 1-hour one is due: one e-mail to the early registrant only
        Mail::assertSent(MeetReminderMail::class, 1);
        Mail::assertSent(MeetReminderMail::class, fn (MeetReminderMail $m) => $m->hasTo('early@example.com') && $m->offset === 60);
        $this->assertEqualsCanonicalizing([1440, 60], $early->fresh()->remindersSent);
        $this->assertEqualsCanonicalizing([1440, 60], $late->fresh()->remindersSent);

        $this->artisan('meet:reminders')->assertSuccessful();
        Mail::assertSent(MeetReminderMail::class, 1);
    }

    public function test_nothing_before_the_moment_and_the_host_when_asked(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner, ['scheduledAt' => now()->addHours(5), 'reminders' => ['offsets' => [60], 'host' => true]]);
        $this->registrant($room, 'guest@example.com', now()->subDay()->toDateTimeString());

        $this->artisan('meet:reminders');
        Mail::assertNothingSent();

        $this->travel(4)->hours();
        $this->travel(5)->minutes();
        $this->artisan('meet:reminders');

        Mail::assertSent(MeetReminderMail::class, 2);
        Mail::assertSent(MeetReminderMail::class, fn (MeetReminderMail $m) => $m->hasTo($owner->email) && $m->registration === null);
        $this->assertSame([60], $room->fresh()->remindersSent);
    }

    public function test_rooms_without_a_date_and_owners_on_hold_send_nothing(): void
    {
        $onHold = $this->meetRoom(User::factory()->suspended()->create(), ['scheduledAt' => now()->addMinutes(30), 'reminders' => ['offsets' => [60]]]);
        $undated = $this->meetRoom(User::factory()->create(), ['reminders' => ['offsets' => [60]]]);
        $this->registrant($onHold, 'a@example.com', now()->subDay()->toDateTimeString());
        $this->registrant($undated, 'b@example.com', now()->subDay()->toDateTimeString());

        $this->artisan('meet:reminders');

        Mail::assertNothingSent();
    }

    public function test_they_work_on_free_too(): void
    {
        $room = $this->meetRoom(User::factory()->create(), ['scheduledAt' => now()->addMinutes(30), 'reminders' => ['offsets' => [60]]]);
        $this->registrant($room, 'a@example.com', now()->subDay()->toDateTimeString());

        $this->artisan('meet:reminders');

        Mail::assertSent(MeetReminderMail::class, 1);
    }

    public function test_the_reminder_shows_the_registrants_own_time(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create(), ['title' => 'Sales webinar', 'scheduledAt' => now('Asia/Manila')->setTime(21, 0)->addDay(), 'reminders' => ['offsets' => [60]]]);
        $registration = $this->registrant($room, 'ny@example.com');

        $html = (new MeetReminderMail($room, 60, $registration))->render();

        $this->assertStringContainsString('8:00 AM (New York time)', $html);
        $this->assertStringContainsString($registration->token, $html);
    }
}
