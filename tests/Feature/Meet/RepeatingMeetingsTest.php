<?php

namespace Tests\Feature\Meet;

use App\Mail\MeetCustomMail;
use App\Mail\MeetReminderMail;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Meet\MeetRepeats;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Repeating meetings and webinars: the form stores a rule (every day, weekday,
 * week on chosen days, 2 weeks, month by date or by weekday; ends never,
 * after N times or on a date), the pages say it in words, the same link
 * moves on to the next date once one has passed (meet:repeats), each date
 * gets its own reminders and its own e-mails after, a date can be skipped,
 * and the calendar files repeat too.
 */
class RepeatingMeetingsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        MeetRooms::flush();
        // Tuesday, December 22, 2026, 9 AM in Manila
        $this->travelTo(Carbon::parse('2026-12-22 09:00', 'Asia/Manila'));
    }

    /** @param  array<string, mixed>  $rule */
    private function weekly(User $owner, array $rule = [], array $attributes = []): MeetRoom
    {
        return $this->meetRoom($owner, $attributes + [
            'scheduledAt' => Carbon::parse('2026-12-25 15:00', 'Asia/Manila'),
            'durationMinutes' => 60,
            'repeatRule' => $rule + ['freq' => 'weekly', 'days' => [5], 'monthly' => 'date', 'ends' => 'never', 'count' => null, 'until' => null, 'from' => '2026-12-25 15:00', 'skips' => []],
        ]);
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return list<string>
     */
    private function dates(array $rule, int $limit = 6): array
    {
        $rule += ['days' => [], 'monthly' => 'date', 'ends' => 'never', 'count' => null, 'until' => null, 'skips' => []];
        $first = Carbon::createFromFormat('Y-m-d H:i', $rule['from'], 'Asia/Manila');

        return array_map(fn (Carbon $d) => $d->copy()->timezone('Asia/Manila')->format('D Y-m-d H:i'),
            array_merge([$first], MeetRepeats::datesAfter($rule, $first, $limit - 1)));
    }

    public function test_a_weekly_meeting_is_scheduled_and_shown_in_words(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('meetings.store'), [
            'title' => 'Friday sync', 'date' => '2026-12-25', 'time' => '15:00', 'duration' => 60, 'mode' => 'meeting',
            'repeat' => ['freq' => 'weekly', 'days' => [5], 'ends' => 'count', 'count' => 6],
        ])->assertRedirect(route('meetings.show', MeetRoom::query()->latest('id')->value('id')).'#form');

        $room = MeetRoom::where('title', 'Friday sync')->firstOrFail();
        $this->assertSame('weekly', $room->repeatRule['freq']);
        $this->assertSame([5], $room->repeatRule['days']);
        $this->assertSame('2026-12-25 15:00', $room->repeatRule['from']);
        $this->assertSame('Every Friday at 3:00 PM, 6 times', MeetRepeats::labelFor($room));

        $this->actingAs($user)->get(route('meetings.index'))->assertOk()
            ->assertSee('Every Friday at 3:00 PM, 6 times')->assertSee('Weekly');
        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('data-repeat-label', false);
        $this->actingAs($user)->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee('Next: Fri, Dec 25, 2026')->assertSee('Fri, Jan 1, 2027 · 3:00 PM');
    }

    public function test_a_meeting_without_a_repeat_stays_a_one_off(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('meetings.store'), [
            'title' => 'Once', 'date' => '2026-12-25', 'time' => '15:00', 'duration' => 60, 'repeat' => ['freq' => 'none', 'ends' => 'count', 'count' => 'x'],
        ])->assertSessionHasNoErrors();

        $room = MeetRoom::where('title', 'Once')->firstOrFail();
        $this->assertNull($room->repeatRule);
        $this->assertFalse(MeetRepeats::repeats($room));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badRepeats(): array
    {
        return [
            'no date' => [['date' => null, 'time' => null, 'repeat' => ['freq' => 'daily']], 'repeat.freq'],
            'weekly without its day' => [['repeat' => ['freq' => 'weekly', 'days' => [1]]], 'repeat.days'],
            'weekly with no day' => [['repeat' => ['freq' => 'weekly']], 'repeat.days'],
            'weekdays from a Saturday' => [['date' => '2026-12-26', 'repeat' => ['freq' => 'weekdays']], 'repeat.freq'],
            'until before the first' => [['repeat' => ['freq' => 'daily', 'ends' => 'until', 'until' => '2026-12-20']], 'repeat.until'],
            'one time only' => [['repeat' => ['freq' => 'daily', 'ends' => 'count', 'count' => 1]], 'repeat.count'],
            'an unknown pattern' => [['repeat' => ['freq' => 'yearly']], 'repeat.freq'],
        ];
    }

    /** @param  array<string, mixed>  $fields */
    #[DataProvider('badRepeats')]
    public function test_a_repeat_that_cannot_work_goes_back_to_the_form(array $fields, string $error): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->from(route('meetings.index'))->post(route('meetings.store'), array_merge([
            'title' => 'Sync', 'date' => '2026-12-25', 'time' => '15:00', 'duration' => 60,
        ], $fields))->assertRedirect(route('meetings.index'))->assertSessionHasErrors($error);

        $this->assertSame(0, MeetRoom::count());
    }

    public function test_the_patterns_give_the_right_dates(): void
    {
        $this->assertSame(['Fri 2026-12-25 15:00', 'Mon 2026-12-28 15:00', 'Tue 2026-12-29 15:00', 'Wed 2026-12-30 15:00'],
            $this->dates(['freq' => 'weekdays', 'from' => '2026-12-25 15:00'], 4));
        $this->assertSame(['Mon 2026-12-28 09:00', 'Wed 2026-12-30 09:00', 'Mon 2027-01-04 09:00', 'Wed 2027-01-06 09:00'],
            $this->dates(['freq' => 'weekly', 'days' => [1, 3], 'from' => '2026-12-28 09:00'], 4));
        $this->assertSame(['Fri 2026-12-25 15:00', 'Fri 2027-01-08 15:00', 'Fri 2027-01-22 15:00'],
            $this->dates(['freq' => 'biweekly', 'days' => [5], 'from' => '2026-12-25 15:00'], 3));
        // the 31st: months without one are left out
        $this->assertSame(['Thu 2026-12-31 19:00', 'Sun 2027-01-31 19:00', 'Wed 2027-03-31 19:00'],
            $this->dates(['freq' => 'monthly', 'from' => '2026-12-31 19:00'], 3));
        // the 4th Friday, and the last Friday (from a 5th one)
        $this->assertSame(['Fri 2026-12-25 15:00', 'Fri 2027-01-22 15:00', 'Fri 2027-02-26 15:00'],
            $this->dates(['freq' => 'monthly', 'monthly' => 'weekday', 'from' => '2026-12-25 15:00'], 3));
        $this->assertSame(['Fri 2027-01-29 15:00', 'Fri 2027-02-26 15:00', 'Fri 2027-03-26 15:00'],
            $this->dates(['freq' => 'monthly', 'monthly' => 'weekday', 'from' => '2027-01-29 15:00'], 3));
        // ends after 3 times, or on a date
        $this->assertSame(['Fri 2026-12-25 15:00', 'Sat 2026-12-26 15:00', 'Sun 2026-12-27 15:00'],
            $this->dates(['freq' => 'daily', 'ends' => 'count', 'count' => 3, 'from' => '2026-12-25 15:00'], 10));
        $this->assertSame(['Fri 2026-12-25 15:00', 'Fri 2027-01-01 15:00'],
            $this->dates(['freq' => 'weekly', 'days' => [5], 'ends' => 'until', 'until' => '2027-01-07', 'from' => '2026-12-25 15:00'], 10));

        $this->assertSame('Every 2 weeks on Monday and Wednesday at 9:00 AM', MeetRepeats::label(['freq' => 'biweekly', 'days' => [3, 1], 'monthly' => 'date', 'ends' => 'never', 'count' => null, 'until' => null, 'from' => '2026-12-28 09:00', 'skips' => []]));
        $this->assertSame('Every month on the last Friday at 3:00 PM, until Jun 30, 2027', MeetRepeats::label(['freq' => 'monthly', 'days' => [], 'monthly' => 'weekday', 'ends' => 'until', 'count' => null, 'until' => '2027-06-30', 'from' => '2027-01-29 15:00', 'skips' => []]));
    }

    public function test_the_room_moves_on_to_the_next_date_once_one_has_passed(): void
    {
        $room = $this->weekly(User::factory()->create(), [], ['remindersSent' => [60], 'reminders' => ['offsets' => [60], 'host' => false]]);
        $registration = MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Ana', 'email' => 'ana@example.com', 'remindersSent' => [60]]);

        $this->travelTo(Carbon::parse('2026-12-25 16:10', 'Asia/Manila'));
        $this->artisan('meet:repeats')->assertSuccessful();
        $this->assertTrue($room->fresh()->scheduledAt->eq(Carbon::parse('2026-12-25 15:00', 'Asia/Manila')), 'not before the grace after its end');

        $this->travelTo(Carbon::parse('2026-12-25 16:31', 'Asia/Manila'));
        $this->artisan('meet:repeats')->expectsOutputToContain('1 room moved on')->assertSuccessful();

        $room->refresh();
        $this->assertTrue($room->scheduledAt->eq(Carbon::parse('2027-01-01 15:00', 'Asia/Manila')));
        $this->assertTrue($room->previousAt->eq(Carbon::parse('2026-12-25 15:00', 'Asia/Manila')));
        $this->assertNull($room->remindersSent);
        $this->assertNull($registration->fresh()->remindersSent);
        $this->assertSame($room->code, MeetRoom::find($room->id)->code, 'the same link');
    }

    public function test_a_date_that_runs_late_is_waited_for(): void
    {
        $owner = User::factory()->create();
        $room = $this->weekly($owner);
        $session = MeetSession::create(['roomId' => $room->id, 'usersId' => $owner->id, 'engine' => 'p2p', 'startedAt' => Carbon::parse('2026-12-25 15:00', 'Asia/Manila')]);
        $room->forceFill(['sessionId' => $session->id, 'status' => 'live'])->save();

        $this->travelTo(Carbon::parse('2026-12-25 18:00', 'Asia/Manila'));
        $this->artisan('meet:repeats');
        $this->assertTrue($room->fresh()->scheduledAt->eq(Carbon::parse('2026-12-25 15:00', 'Asia/Manila')));

        $session->forceFill(['endedAt' => now()])->save();
        $this->artisan('meet:repeats');
        $this->assertTrue($room->fresh()->scheduledAt->eq(Carbon::parse('2027-01-01 15:00', 'Asia/Manila')));
    }

    public function test_the_series_ends_after_its_last_date(): void
    {
        $room = $this->weekly(User::factory()->create(), ['ends' => 'count', 'count' => 2]);

        $this->travelTo(Carbon::parse('2026-12-25 17:00', 'Asia/Manila'));
        $this->artisan('meet:repeats');
        $this->assertTrue($room->fresh()->scheduledAt->eq(Carbon::parse('2027-01-01 15:00', 'Asia/Manila')));

        $this->travelTo(Carbon::parse('2027-01-01 17:00', 'Asia/Manila'));
        $this->artisan('meet:repeats');
        $room->refresh();
        $this->assertTrue($room->scheduledAt->eq(Carbon::parse('2027-01-01 15:00', 'Asia/Manila')), 'the last date stays');
        $this->assertTrue($room->repeatRule['ended']);
        $this->assertFalse(MeetRepeats::repeats($room));
        $this->assertNull(MeetRepeats::labelFor($room));
    }

    public function test_each_date_gets_its_reminders_and_its_e_mails_after(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->weekly($owner, [], [
            'reminders' => ['offsets' => [60], 'host' => false],
            'emails' => ['thanks' => ['on' => true, 'hours' => 1], 'missed' => ['on' => true, 'hours' => 1]],
        ]);
        $ana = MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Ana', 'email' => 'ana@example.com']);

        // the first date: its reminder, then Ana comes
        $this->travelTo(Carbon::parse('2026-12-25 14:05', 'Asia/Manila'));
        $this->artisan('meet:reminders');
        Mail::assertSent(MeetReminderMail::class, 1);
        $session = MeetSession::create(['roomId' => $room->id, 'usersId' => $owner->id, 'engine' => 'p2p', 'startedAt' => Carbon::parse('2026-12-25 15:00', 'Asia/Manila'), 'endedAt' => Carbon::parse('2026-12-25 16:00', 'Asia/Manila')]);
        MeetParticipant::create(['roomId' => $room->id, 'sessionId' => $session->id, 'peerId' => 'p-ana', 'secretHash' => hash('sha256', 'x'), 'registrationId' => $ana->id, 'name' => 'Ana', 'role' => 'guest', 'status' => 'left', 'seconds' => 3600]);

        // it passes: on to the next Friday; the e-mail after goes for the first date
        $this->travelTo(Carbon::parse('2026-12-25 17:05', 'Asia/Manila'));
        $this->artisan('meet:repeats');
        $this->artisan('meet:reminders');
        Mail::assertSent(MeetCustomMail::class, fn (MeetCustomMail $m) => $m->kind === 'thanks' && $m->hasTo('ana@example.com'));
        Mail::assertSent(MeetCustomMail::class, 1);

        // the next date: its own reminder; Ana doesn't come this time
        $this->travelTo(Carbon::parse('2027-01-01 14:05', 'Asia/Manila'));
        $this->artisan('meet:reminders');
        Mail::assertSent(MeetReminderMail::class, 2);
        MeetSession::create(['roomId' => $room->id, 'usersId' => $owner->id, 'engine' => 'p2p', 'startedAt' => Carbon::parse('2027-01-01 15:00', 'Asia/Manila'), 'endedAt' => Carbon::parse('2027-01-01 16:00', 'Asia/Manila')]);

        $this->travelTo(Carbon::parse('2027-01-01 17:05', 'Asia/Manila'));
        $this->artisan('meet:repeats');
        $this->artisan('meet:reminders');
        Mail::assertSent(MeetCustomMail::class, fn (MeetCustomMail $m) => $m->kind === 'missed' && $m->hasTo('ana@example.com'));
        Mail::assertSent(MeetCustomMail::class, 2);

        $this->artisan('meet:reminders');
        Mail::assertSent(MeetCustomMail::class, 2);
    }

    public function test_a_date_can_be_skipped_and_brought_back(): void
    {
        $owner = User::factory()->create();
        $room = $this->weekly($owner, [], ['remindersSent' => [1440]]);

        $this->actingAs($owner)->put(route('meetings.dates', $room->id), ['date' => '2026-12-25', 'skip' => 1])
            ->assertRedirect(route('meetings.show', $room->id).'#dates')->assertSessionHas('success');
        $room->refresh();
        $this->assertTrue($room->scheduledAt->eq(Carbon::parse('2027-01-01 15:00', 'Asia/Manila')));
        $this->assertSame(['2026-12-25'], $room->repeatRule['skips']);
        $this->assertNull($room->remindersSent);
        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertSee('Skipped')->assertSee('Bring back');

        $this->actingAs($owner)->put(route('meetings.dates', $room->id), ['date' => '2026-12-25', 'skip' => 0])->assertSessionHas('success');
        $room->refresh();
        $this->assertTrue($room->scheduledAt->eq(Carbon::parse('2026-12-25 15:00', 'Asia/Manila')));
        $this->assertSame([], $room->repeatRule['skips']);

        // not a date of the series, someone else's room, and the only date left
        $this->actingAs($owner)->put(route('meetings.dates', $room->id), ['date' => '2026-12-24', 'skip' => 1])->assertSessionHas('error');
        $this->actingAs(User::factory()->create())->put(route('meetings.dates', $room->id), ['date' => '2026-12-25', 'skip' => 1])->assertNotFound();
        $last = $this->weekly($owner, ['ends' => 'count', 'count' => 1]);
        $this->actingAs($owner)->put(route('meetings.dates', $last->id), ['date' => '2026-12-25', 'skip' => 1])->assertSessionHas('error');
        $this->assertSame([], $last->fresh()->repeatRule['skips']);
    }

    public function test_editing_keeps_the_skipped_dates_and_counts_what_is_left(): void
    {
        $owner = User::factory()->create();
        $room = $this->weekly($owner, ['ends' => 'count', 'count' => 5, 'skips' => ['2027-01-08']]);
        $room->forceFill(['scheduledAt' => Carbon::parse('2027-01-01 15:00', 'Asia/Manila')])->save();

        $form = $this->actingAs($owner)->get(route('meetings.index'))->viewData('upcoming')->first()['form'];
        $this->assertSame(['freq' => 'weekly', 'days' => [5], 'monthly' => 'date', 'ends' => 'count', 'count' => 4, 'until' => ''], $form['repeat']);

        $this->actingAs($owner)->put(route('meetings.update', $room->id), [
            'title' => 'Renamed', 'date' => '2027-01-01', 'time' => '15:00', 'duration' => 60, 'repeat' => $form['repeat'],
        ])->assertSessionHasNoErrors();

        $rule = $room->fresh()->repeatRule;
        $this->assertSame('2027-01-01 15:00', $rule['from']);
        $this->assertSame(4, $rule['count']);
        $this->assertSame(['2027-01-08'], $rule['skips']);
    }

    public function test_the_calendar_files_repeat(): void
    {
        $room = $this->weekly(User::factory()->create(), ['ends' => 'count', 'count' => 6, 'skips' => ['2027-01-08']]);
        $registration = MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Ana', 'email' => 'ana@example.com']);

        $ics = $this->get(route('room.registered.ics', ['code' => $room->code, 'token' => $registration->token]))->assertOk()->getContent();
        $this->assertStringContainsString('DTSTART;TZID=Asia/Manila:20261225T150000', $ics);
        $this->assertStringContainsString('RRULE:FREQ=WEEKLY;BYDAY=FR;COUNT=6', $ics);
        $this->assertStringContainsString('EXDATE;TZID=Asia/Manila:20270108T150000', $ics);
        $this->assertStringContainsString('BEGIN:VTIMEZONE', $ics);

        $page = $this->get(route('room.registered', ['code' => $room->code, 'token' => $registration->token]))->assertOk();
        $page->assertSee('Every Friday at 3:00 PM, 6 times')->assertSee('recur=RRULE', false);
    }

    public function test_a_pre_recorded_webinar_plays_again_on_its_next_date(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->webinarRoom($owner, [
            'webinarKind' => 'recorded', 'videoMediaId' => 9, 'videoSeconds' => 1800, 'durationMinutes' => 30,
            'scheduledAt' => Carbon::parse('2026-12-23 20:00', 'Asia/Manila'),
            'repeatRule' => ['freq' => 'daily', 'from' => '2026-12-23 20:00', 'ends' => 'never'],
        ]);

        $this->travelTo(Carbon::parse('2026-12-23 20:33', 'Asia/Manila'));
        $this->artisan('meet:repeats');
        $this->assertTrue($room->fresh()->scheduledAt->eq(Carbon::parse('2026-12-23 20:00', 'Asia/Manila')), 'the video is still ending');

        $this->travelTo(Carbon::parse('2026-12-23 20:36', 'Asia/Manila'));
        $this->artisan('meet:repeats');
        $this->assertTrue($room->fresh()->scheduledAt->eq(Carbon::parse('2026-12-24 20:00', 'Asia/Manila')));
    }
}
