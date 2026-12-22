<?php

namespace App\Console\Commands;

use App\Mail\MeetCustomMail;
use App\Mail\MeetReminderMail;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Services\Meet\MeetEmails;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSessions;
use Illuminate\Console\Command;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * E-mails around scheduled meetings (every 5 minutes on the scheduler).
 *
 * Reminders: a reminder set for N minutes before the start goes to every
 * registrant once that moment has passed, at most one e-mail per person per
 * run (the latest one due), and never twice. Someone who registered after a
 * reminder's moment skips it: their confirmation was more recent. The host
 * gets them too when the room asks (reminders.host: booked meetings).
 *
 * After the meeting (MeetEmails thanks / missed): once the meeting has ended
 * (its sessions from 2 hours before the start on are all closed), the chosen
 * hours later "Thanks for coming" goes to those who came in and "Sorry we
 * missed you" to those who registered before the end but never came in. Who
 * came: a visit of theirs (meet_participants.registrationId) in one of those
 * sessions, or their first visit (meet_registrations.joinedAt) on or after the
 * window's start. One per person per date (followUpSentAt); meetings that started
 * more than FOLLOW_UP_DAYS ago are left alone. A repeating meeting that has
 * moved on to its next date (meet:repeats) gets them for the date before
 * (previousAt), from the sessions up to the next date's window; its reminders
 * start over for each date.
 *
 * Cancelled registrations get nothing; a failed e-mail is reported and not
 * tried again; --limit caps every e-mail of a run together.
 */
class MeetReminders extends Command
{
    /** After-the-meeting e-mails only look at meetings that started within this many days. */
    public const FOLLOW_UP_DAYS = 7;

    /** A meeting's sessions count from this many minutes before its start (hosts open early). */
    public const EARLY_MINUTES = 120;

    protected $signature = 'meet:reminders {--limit=300 : At most this many e-mails per run}';

    protected $description = 'Send the e-mail reminders due before scheduled meetings and the e-mails after them';

    /** E-mails tried this run (sent or failed): what --limit counts. */
    private int $sent = 0;

    /** E-mails that went out this run. */
    private int $delivered = 0;

    private int $limit = 300;

    public function handle(): int
    {
        $this->limit = max(1, (int) $this->option('limit'));
        $this->sent = $this->delivered = 0;

        $this->reminders(now());
        $reminders = $this->delivered;
        $this->followUps(now());
        $after = $this->delivered - $reminders;

        $this->info($reminders.' '.($reminders === 1 ? 'reminder' : 'reminders').' sent, '.$after.' '.($after === 1 ? 'e-mail' : 'e-mails').' after meetings.');

        return self::SUCCESS;
    }

    private function reminders(Carbon $now): void
    {
        MeetRoom::active()
            ->whereNotNull('reminders')
            ->whereNotNull('scheduledAt')
            ->where('scheduledAt', '>', $now)
            ->where('scheduledAt', '<=', $now->copy()->addMinutes(MeetJoinForms::MAX_REMINDER_MINUTES))
            ->orderBy('scheduledAt')
            ->limit(1000)
            ->get()
            ->each(function (MeetRoom $room) use ($now) {
                if ($this->sent >= $this->limit || ! MeetJoinForms::remindersActive($room)) {
                    return;
                }
                $settings = MeetJoinForms::reminders($room);
                $due = array_values(array_filter($settings['offsets'], fn (int $m) => $now->gte($room->scheduledAt->copy()->subMinutes($m))));
                if ($due === []) {
                    return;
                }
                $latest = min($due);

                $room->registrations()->whereNull('cancelledAt')->orderBy('id')->get()
                    ->each(function (MeetRegistration $registration) use ($room, $due, $latest) {
                        $done = array_map('intval', (array) $registration->remindersSent);
                        $todo = array_values(array_diff($due, $done));
                        if ($todo === [] || $this->sent >= $this->limit) {
                            return;
                        }
                        $registeredAfter = $registration->created_at && $registration->created_at->gt($room->scheduledAt->copy()->subMinutes($latest));
                        if (in_array($latest, $todo, true) && ! $registeredAfter) {
                            $this->mail($registration->email, $registration->name, new MeetReminderMail($room, $latest, $registration));
                        }
                        $registration->forceFill(['remindersSent' => array_values(array_unique(array_merge($done, $due)))])->save();
                    });

                $hostDone = array_map('intval', (array) $room->remindersSent);
                if ($settings['host'] && array_diff($due, $hostDone) !== [] && $this->sent < $this->limit) {
                    $owner = MeetRooms::owner($room);
                    if ($owner && in_array($latest, array_diff($due, $hostDone), true)) {
                        $this->mail($owner->email, $owner->name, new MeetReminderMail($room, $latest));
                    }
                    $room->forceFill(['remindersSent' => array_values(array_unique(array_merge($hostDone, $due)))])->save();
                }
            });
    }

    private function followUps(Carbon $now): void
    {
        $since = $now->copy()->subDays(self::FOLLOW_UP_DAYS);
        MeetRoom::active()
            ->whereNotNull('emails')
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('scheduledAt')->where('scheduledAt', '<=', $now)->where('scheduledAt', '>=', $since))
                // a repeating meeting has moved on to its next date: the e-mails go for the one before
                ->orWhere(fn ($q) => $q->whereNotNull('previousAt')->where('previousAt', '<=', $now)->where('previousAt', '>=', $since)))
            ->orderBy('id')
            ->limit(1000)
            ->get()
            ->each(function (MeetRoom $room) use ($now, $since) {
                if ($this->sent >= $this->limit || ! MeetRooms::ownerActive($room)) {
                    return;
                }
                $after = MeetEmails::followUps($room);
                if ($after === [] || MeetSessions::current($room)) {
                    return;
                }
                $moved = $room->scheduledAt === null || $room->scheduledAt->gt($now);
                $date = $moved ? $room->previousAt : $room->scheduledAt;
                if (! $date || $date->lt($since)) {
                    return;
                }
                $windowStart = $date->copy()->subMinutes(self::EARLY_MINUTES);
                $windowEnd = $moved && $room->scheduledAt ? $room->scheduledAt->copy()->subMinutes(self::EARLY_MINUTES) : null;
                $sessions = MeetSession::where('roomId', $room->id)->where('startedAt', '>=', $windowStart)
                    ->when($windowEnd, fn ($q) => $q->where('startedAt', '<', $windowEnd))->get(['id', 'endedAt']);
                if ($sessions->isEmpty() || $sessions->contains(fn (MeetSession $s) => $s->endedAt === null)) {
                    return;
                }
                $ended = $sessions->max('endedAt');
                $due = array_filter($after, fn (int $hours) => $now->gte($ended->copy()->addHours($hours)));
                if ($due === []) {
                    return;
                }
                $came = MeetParticipant::whereIn('sessionId', $sessions->pluck('id'))->whereNotNull('registrationId')
                    ->distinct()->pluck('registrationId')->map(fn ($id) => (int) $id)->all();

                // one per person per date: someone of a repeating meeting got the last one for an earlier date
                $room->registrations()->whereNull('cancelledAt')
                    ->where(fn ($q) => $q->whereNull('followUpSentAt')->orWhere('followUpSentAt', '<', $windowStart))
                    ->where('created_at', '<=', $ended)->orderBy('id')->get()
                    ->each(function (MeetRegistration $registration) use ($room, $due, $came, $windowStart) {
                        if ($this->sent >= $this->limit) {
                            return false;
                        }
                        $attended = in_array((int) $registration->id, $came, true)
                            || ($registration->joinedAt && $registration->joinedAt->gte($windowStart));
                        $kind = $attended ? 'thanks' : 'missed';
                        if (! isset($due[$kind])) {
                            return;
                        }
                        $rendered = MeetEmails::render($room, MeetEmails::template($room, $kind), MeetEmails::values($room, $registration, $kind));
                        $registration->forceFill(['followUpSentAt' => now()])->save();
                        $this->mail($registration->email, $registration->name, new MeetCustomMail($room, $kind, $rendered));
                    });
            });
    }

    /** Sends one e-mail now; a failure is reported (and counted, so a broken mailer can't spin through everyone). */
    private function mail(string $email, string $name, Mailable $mail): bool
    {
        $this->sent++;
        try {
            Mail::to($email, $name)->send($mail);
            $this->delivered++;

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
