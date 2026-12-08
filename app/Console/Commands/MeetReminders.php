<?php

namespace App\Console\Commands;

use App\Mail\MeetReminderMail;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetRooms;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * E-mail reminders before scheduled meetings (paid plans; every 5 minutes on
 * the scheduler). A reminder set for N minutes before the start goes to every
 * registrant once that moment has passed, at most one e-mail per person per
 * run (the latest one due), and never twice. Someone who registered after a
 * reminder's moment skips it: their confirmation was more recent. The host
 * gets them too when the room asks (reminders.host: booked meetings).
 */
class MeetReminders extends Command
{
    protected $signature = 'meet:reminders {--limit=300 : At most this many e-mails per run}';

    protected $description = 'Send the e-mail reminders that are due before scheduled meetings';

    public function handle(): int
    {
        $now = now();
        $longest = max(array_keys(MeetJoinForms::REMINDER_OFFSETS));
        $sent = 0;
        $limit = max(1, (int) $this->option('limit'));

        MeetRoom::active()
            ->whereNotNull('reminders')
            ->whereNotNull('scheduledAt')
            ->where('scheduledAt', '>', $now)
            ->where('scheduledAt', '<=', $now->copy()->addMinutes($longest))
            ->orderBy('scheduledAt')
            ->limit(500)
            ->get()
            ->each(function (MeetRoom $room) use ($now, &$sent, $limit) {
                if ($sent >= $limit || ! MeetJoinForms::remindersActive($room)) {
                    return;
                }
                $settings = MeetJoinForms::reminders($room);
                $due = array_values(array_filter($settings['offsets'], fn (int $m) => $now->gte($room->scheduledAt->copy()->subMinutes($m))));
                if ($due === []) {
                    return;
                }
                $latest = min($due);

                $room->registrations()->whereNull('cancelledAt')->orderBy('id')->get()
                    ->each(function (MeetRegistration $registration) use ($room, $due, $latest, &$sent, $limit) {
                        $done = array_map('intval', (array) $registration->remindersSent);
                        $todo = array_values(array_diff($due, $done));
                        if ($todo === [] || $sent >= $limit) {
                            return;
                        }
                        $registeredAfter = $registration->created_at && $registration->created_at->gt($room->scheduledAt->copy()->subMinutes($latest));
                        if (in_array($latest, $todo, true) && ! $registeredAfter && $this->mail($registration->email, $registration->name, new MeetReminderMail($room, $latest, $registration))) {
                            $sent++;
                        }
                        $registration->forceFill(['remindersSent' => array_values(array_unique(array_merge($done, $due)))])->save();
                    });

                $hostDone = array_map('intval', (array) $room->remindersSent);
                if ($settings['host'] && array_diff($due, $hostDone) !== [] && $sent < $limit) {
                    $owner = MeetRooms::owner($room);
                    if ($owner && in_array($latest, array_diff($due, $hostDone), true) && $this->mail($owner->email, $owner->name, new MeetReminderMail($room, $latest))) {
                        $sent++;
                    }
                    $room->forceFill(['remindersSent' => array_values(array_unique(array_merge($hostDone, $due)))])->save();
                }
            });

        $this->info($sent.' '.($sent === 1 ? 'reminder' : 'reminders').' sent.');

        return self::SUCCESS;
    }

    private function mail(string $email, string $name, MeetReminderMail $mail): bool
    {
        try {
            Mail::to($email, $name)->send($mail);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
