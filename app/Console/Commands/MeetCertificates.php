<?php

namespace App\Console\Commands;

use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Services\Certificates\Certificates;
use App\Services\Meet\MeetRooms;
use Illuminate\Console\Command;

/**
 * Certificates of attendance (every 5 minutes on the scheduler): for each
 * room that gives them, every session that ended since they were switched on
 * (a few minutes ago at least, in case the host comes back in; at most
 * Certificates::LOOK_BACK_DAYS ago) gets its certificates, once; a session
 * picked up again and ended later is looked at again (nobody gets two).
 */
class MeetCertificates extends Command
{
    protected $signature = 'meet:certificates';

    protected $description = 'Give certificates of attendance for the sessions that just ended';

    public function handle(): int
    {
        $given = $emailed = 0;
        $rooms = MeetRoom::active()->whereNotNull('certificates')->orderBy('id')->limit(5000)->get()
            ->filter(fn (MeetRoom $room) => Certificates::settings($room)['on'] && MeetRooms::ownerActive($room))
            ->keyBy('id');
        $oldest = now()->subDays(Certificates::LOOK_BACK_DAYS);

        if ($rooms->isNotEmpty()) {
            MeetSession::whereIn('roomId', $rooms->keys())
                ->whereNotNull('endedAt')
                ->where('endedAt', '<=', now()->subMinutes(Certificates::RESUME_GRACE))
                ->where('endedAt', '>=', $oldest)
                ->where(fn ($q) => $q->whereNull('certificatesAt')->orWhereColumn('certificatesAt', '<', 'endedAt'))
                ->orderBy('endedAt')
                ->limit(500)
                ->get()
                ->each(function (MeetSession $session) use ($rooms, &$given, &$emailed) {
                    $room = $rooms[$session->roomId];
                    $since = Certificates::settings($room)['since'];
                    if ($since && $session->endedAt->lt($since)) {
                        return;
                    }
                    $done = Certificates::forSession($room, $session);
                    $given += $done['given'];
                    $emailed += $done['emailed'];
                });
        }

        $this->info($given.' '.($given === 1 ? 'certificate' : 'certificates').' given, '.$emailed.' e-mailed.');

        return self::SUCCESS;
    }
}
