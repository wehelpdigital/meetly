<?php

namespace App\Services\Meet;

use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Services\Usage\UsageMeter;
use App\Services\Usage\WebinarMinutes;
use App\Support\Plans;
use Illuminate\Support\Facades\DB;

/**
 * What a live run uses up, counted from the polls of the people in it:
 *
 *   webinar time    while a webinar is on air with more people in than its owner's plan holds: one minute a
 *                   minute, whatever the size of the audience. Rehearsing off air, and an audience that fits
 *                   the plan, cost nothing
 *   free minutes    on a plan with a monthly limit: while two or more people are in (a webinar that its
 *                   owner's webinar time can pay for does not count)
 *
 * The time is kept on the run (meet_sessions.webinarSeconds, countedSeconds);
 * each full minute of webinar time is taken off the owner's balance at once.
 * Of the polls that come in together only one counts: it moves meteredAt on.
 */
final class MeetMeter
{
    public const WEBINAR = 'webinar';

    public const MINUTES = 'minutes';

    /** Time is written down at most every this many seconds. */
    private const EVERY = 5;

    /** A longer silence than this between two polls is not counted (nobody's page was open). */
    private const LONGEST_GAP = 30;

    /** Is anything about this room ever counted? (On Starter a meeting is not, which saves every poll a question.) */
    public static function applies(MeetRoom $room): bool
    {
        return $room->isWebinar() || self::monthlyLimit($room) > 0;
    }

    /** What is being used up right now with $present people in, or null. */
    public static function counting(MeetRoom $room, MeetSession $s, int $present): ?string
    {
        if ($present > MeetRooms::planSize($room) && WebinarCast::isOnAir($room, $s)) {
            return self::WEBINAR;
        }

        return $present >= 2 && self::monthlyLimit($room) > 0 && ! MeetRooms::canGrow($room) ? self::MINUTES : null;
    }

    /** Counts the time since the last poll, and takes full minutes of webinar time off the owner's balance. */
    public static function tick(MeetRoom $room, MeetSession $s, int $present): ?string
    {
        $what = self::counting($room, $s, $present);
        if ($what === null) {
            if ($s->meteredAt) {
                self::write($s, ['meteredAt' => null]);
            }

            return null;
        }
        if (! $s->meteredAt) {
            self::write($s, ['meteredAt' => now()] + ($what === self::WEBINAR ? ['engine' => 'watch'] : []));

            return $what;
        }
        $seconds = (int) $s->meteredAt->diffInSeconds(now(), true);
        if ($seconds < self::EVERY) {
            return $what;
        }

        $column = $what === self::WEBINAR ? 'webinarSeconds' : 'countedSeconds';
        $seconds = min($seconds, self::LONGEST_GAP);
        $won = MeetSession::whereKey($s->id)->where('meteredAt', $s->meteredAt)
            ->update(['meteredAt' => now(), $column => DB::raw($column.' + '.$seconds)]) > 0;
        if ($won) {
            $s->forceFill(['meteredAt' => now(), $column => $s->{$column} + $seconds])->syncOriginal();
            if ($what === self::WEBINAR) {
                self::charge($room, $s);
            }
        }

        return $what;
    }

    /**
     * Have the owner's free minutes run out for this room: nobody but a host comes in, unless the people in it
     * were already talking when they did (that meeting can finish).
     */
    public static function outOfMinutes(MeetRoom $room): bool
    {
        $owner = MeetRooms::owner($room);
        if (! $owner || self::monthlyLimit($room) === 0 || MeetRooms::canGrow($room)) {
            return false;
        }
        $running = MeetSessions::resumable($room);

        return (! $running || $running->countedSeconds === 0)
            && app(UsageMeter::class)->meetingMinutesCached($owner, true)['left'] === 0;
    }

    /**
     * What hosts see: the webinar time left (in a webinar that may need it), and the month's free minutes.
     *
     * @return array{webinar: array{left: int, spending: bool, size: int}|null, minutes: array{cap: int, left: int, renews: string}|null}
     */
    public static function forHosts(MeetRoom $room, ?string $counting): array
    {
        $owner = MeetRooms::owner($room);
        $minutes = $owner && self::monthlyLimit($room) > 0 ? app(UsageMeter::class)->meetingMinutesCached($owner) : null;

        return [
            'webinar' => $owner && MeetRooms::wantsAudience($room)
                ? ['left' => WebinarMinutes::leftCached($owner), 'spending' => $counting === self::WEBINAR, 'size' => MeetRooms::planSize($room)]
                : null,
            'minutes' => $minutes && $minutes['cap'] !== null && $counting !== self::WEBINAR ? $minutes : null,
        ];
    }

    private static function charge(MeetRoom $room, MeetSession $s): void
    {
        $due = intdiv($s->webinarSeconds, 60) - $s->chargedMinutes;
        $owner = MeetRooms::owner($room);
        if ($due > 0 && $owner) {
            self::write($s, ['chargedMinutes' => $s->chargedMinutes + $due]);
            WebinarMinutes::spend($owner, $due);
        }
    }

    private static function monthlyLimit(MeetRoom $room): int
    {
        return (int) (MeetRooms::owner($room)?->currentPlan() ?? Plans::get('free'))['monthlyMinutes'];
    }

    /** @param  array<string, mixed>  $fields */
    private static function write(MeetSession $s, array $fields): void
    {
        MeetSession::whereKey($s->id)->update($fields);
        $s->forceFill($fields)->syncOriginalAttributes(array_keys($fields));
    }
}
