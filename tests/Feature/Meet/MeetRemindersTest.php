<?php

namespace Tests\Feature\Meet;

use App\Mail\MeetCustomMail;
use App\Mail\MeetReminderMail;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * meet:reminders: a reminder goes to every registrant once its moment has
 * passed, never twice, one e-mail per person per run (the latest due); people
 * who registered after a reminder's moment skip it; the host gets them when
 * the room asks (booked meetings); Free owners' rooms and meetings with no
 * date send nothing. Custom times work like the presets. After the meeting
 * has ended, "Thanks for coming" goes to those who came in and "Sorry we
 * missed you" to the rest, each once, at the hours the host chose; never
 * while it still runs, never to cancelled registrations.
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

    public function test_custom_reminder_times_work_like_the_presets(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create(), [
            'scheduledAt' => now()->addDays(2)->addMinutes(30),
            'reminders' => ['offsets' => [4320, 2880, 45]],
        ]);
        $registration = $this->registrant($room, 'a@example.com', now()->subDays(5)->toDateTimeString());

        $this->artisan('meet:reminders');

        Mail::assertSent(MeetReminderMail::class, fn (MeetReminderMail $m) => $m->offset === 4320 && $m->envelope()->subject === 'Reminder: Weekly team sync starts in 3 days');
        $this->assertSame([4320], $registration->fresh()->remindersSent);

        $this->travel(31)->minutes();
        $this->artisan('meet:reminders');
        Mail::assertSent(MeetReminderMail::class, fn (MeetReminderMail $m) => $m->offset === 2880 && $m->envelope()->subject === 'Reminder: Weekly team sync starts in 2 days');
        Mail::assertSent(MeetReminderMail::class, 2);
    }

    public function test_after_the_meeting_it_thanks_those_who_came_and_misses_the_rest(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create(), [
            'scheduledAt' => now()->subHours(3),
            'emails' => [
                'thanks' => ['on' => true, 'hours' => 1, 'subject' => 'Thanks, {first_name}!'],
                'missed' => ['on' => true, 'hours' => 2],
            ],
        ]);
        $came = $this->registrant($room, 'came@example.com', now()->subDays(2)->toDateTimeString());
        $cameEarly = $this->registrant($room, 'early@example.com', now()->subDays(2)->toDateTimeString());
        $missed = $this->registrant($room, 'missed@example.com', now()->subDays(2)->toDateTimeString());
        $cancelled = $this->registrant($room, 'cancelled@example.com', now()->subDays(2)->toDateTimeString());
        $cancelled->forceFill(['cancelledAt' => now()->subDay()])->save();
        $session = $this->pastSession($room, now()->subHours(3)->subMinutes(10), now()->subMinutes(90));
        $this->visit($session, $came);
        $cameEarly->forceFill(['joinedAt' => now()->subHours(3)])->save(); // their first visit, in this meeting
        $late = $this->registrant($room, 'late@example.com', now()->subMinutes(30)->toDateTimeString());

        $this->artisan('meet:reminders')->assertSuccessful();

        // 90 minutes after the end: the thanks (1 hour) are due, the "missed you" (2 hours) not yet
        Mail::assertSent(MeetCustomMail::class, 2);
        Mail::assertSent(MeetCustomMail::class, fn (MeetCustomMail $m) => $m->hasTo('came@example.com') && $m->kind === 'thanks' && $m->envelope()->subject === 'Thanks, Guest!');
        Mail::assertSent(MeetCustomMail::class, fn (MeetCustomMail $m) => $m->hasTo('early@example.com') && $m->kind === 'thanks');
        $this->assertNotNull($came->fresh()->followUpSentAt);
        $this->assertNull($missed->fresh()->followUpSentAt);

        $this->travel(31)->minutes();
        $this->artisan('meet:reminders');
        $this->artisan('meet:reminders');

        Mail::assertSent(MeetCustomMail::class, 3);
        Mail::assertSent(MeetCustomMail::class, fn (MeetCustomMail $m) => $m->hasTo('missed@example.com') && $m->kind === 'missed'
            && $m->envelope()->subject === 'Sorry we missed you at Weekly team sync');
        Mail::assertNotSent(MeetCustomMail::class, fn (MeetCustomMail $m) => $m->hasTo('cancelled@example.com') || $m->hasTo('late@example.com'));
        $this->assertNull($late->fresh()->followUpSentAt);
    }

    public function test_nothing_after_while_it_runs_without_a_session_or_when_off(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $emails = ['thanks' => ['on' => true, 'hours' => 1], 'missed' => ['on' => true, 'hours' => 1]];
        $running = $this->meetRoom($owner, ['scheduledAt' => now()->subHours(3), 'emails' => $emails]);
        $this->pastSession($running, now()->subHours(3), now()->subHours(2));
        $open = $this->pastSession($running, now()->subMinutes(70), null); // they opened it again and are still in
        $running->forceFill(['sessionId' => $open->id, 'status' => 'live'])->save();
        $neverHeld = $this->meetRoom($owner, ['scheduledAt' => now()->subHours(3), 'emails' => $emails]);
        $switchedOff = $this->meetRoom($owner, ['scheduledAt' => now()->subHours(3), 'emails' => ['thanks' => ['on' => false], 'missed' => ['on' => false]]]);
        $this->pastSession($switchedOff, now()->subHours(3), now()->subHours(2));
        $longAgo = $this->meetRoom($owner, ['scheduledAt' => now()->subDays(9), 'emails' => $emails]);
        $this->pastSession($longAgo, now()->subDays(9), now()->subDays(9)->addHour());
        foreach ([$running, $neverHeld, $switchedOff, $longAgo] as $room) {
            $this->registrant($room, 'guest'.$room->id.'@example.com', now()->subDays(10)->toDateTimeString());
        }

        $this->artisan('meet:reminders');

        Mail::assertNothingSent();
    }

    public function test_a_failed_e_mail_is_not_tried_again(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create(), ['scheduledAt' => now()->subHours(3), 'emails' => ['missed' => ['on' => true, 'hours' => 1]]]);
        $this->pastSession($room, now()->subHours(3), now()->subHours(2));
        $registration = $this->registrant($room, 'a@example.com', now()->subDay()->toDateTimeString());
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('Mail server down'));

        $this->artisan('meet:reminders')->assertSuccessful();
        $this->artisan('meet:reminders')->assertSuccessful();

        $this->assertNotNull($registration->fresh()->followUpSentAt);
    }

    private function pastSession(MeetRoom $room, mixed $startedAt, mixed $endedAt): MeetSession
    {
        return MeetSession::create(['roomId' => $room->id, 'usersId' => $room->usersId, 'engine' => 'p2p', 'startedAt' => $startedAt, 'endedAt' => $endedAt, 'endReason' => $endedAt ? 'empty' : null]);
    }

    private function visit(MeetSession $session, MeetRegistration $registration): MeetParticipant
    {
        return MeetParticipant::create([
            'roomId' => $session->roomId, 'sessionId' => $session->id, 'peerId' => (string) Str::uuid(), 'secretHash' => hash('sha256', 'x'),
            'registrationId' => $registration->id, 'name' => $registration->name, 'role' => 'guest', 'status' => 'left', 'joinedAt' => $session->startedAt,
        ]);
    }
}
