<?php

namespace App\Console\Commands;

use App\Models\MeetRoom;
use App\Services\Meet\MeetRepeats;
use Illuminate\Console\Command;

/**
 * Repeating meetings and webinars (every 5 minutes on the scheduler): once a
 * date has passed, the room moves on to its next one (MeetRepeats::advance),
 * so its page, the dashboard and the join page show it and its reminders go
 * out again. Run before meet:reminders.
 */
class MeetNextDates extends Command
{
    protected $signature = 'meet:repeats';

    protected $description = 'Move repeating meetings and webinars on to their next date once one has passed';

    public function handle(): int
    {
        $moved = 0;
        MeetRoom::active()
            ->whereNotNull('repeatRule')
            ->whereNotNull('scheduledAt')
            ->whereNull('bookingId')
            ->where('scheduledAt', '<=', now())
            ->orderBy('scheduledAt')
            ->limit(2000)
            ->get()
            ->each(function (MeetRoom $room) use (&$moved) {
                if (MeetRepeats::advance($room)) {
                    $moved++;
                }
            });

        $this->info($moved.' '.($moved === 1 ? 'room' : 'rooms').' moved on to the next date.');

        return self::SUCCESS;
    }
}
