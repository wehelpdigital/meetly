<?php

namespace App\Services\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Support\Plans;
use App\Support\WebinarTime;
use Illuminate\Support\Carbon;

/**
 * Live runs of a room (meet_sessions) and the owner's limits on them:
 *
 *   - a session opens when the first person comes in; endsAt = start + the
 *     plan's maxMeetingMinutes (a whole day: "no time limit"), or
 *     plans.webinar.maxSessionMinutes (480) for a webinar;
 *   - it closes when the last person leaves or times out (reopened when
 *     someone is back within a minute: a reload never resets the clock), when
 *     a host ends it, or when a limit is reached;
 *   - in its last 5 minutes every poll carries a countdown, and at endsAt the
 *     meeting ends for everyone with a friendly message;
 *   - what it uses is counted by MeetMeter. When the owner's webinar time
 *     reaches 0 while an audience is using it, the webinar ends after a
 *     5-minute grace (endReason "webinarTime"; the grace clears when more is
 *     bought). Free minutes that run out never end a meeting: it can finish.
 */
final class MeetSessions
{
    /** The countdown shows from this many seconds before the end. */
    public const WARN_SECONDS = 300;

    /** How long a webinar runs on once the owner's webinar time is used up. */
    public const GRACE_MINUTES = 5;

    /** A session left empty this recently is carried on by the next person in. */
    public const RESUME_SECONDS = 60;

    /** The room's open session, or null. */
    public static function current(MeetRoom $room): ?MeetSession
    {
        if (! $room->sessionId) {
            return null;
        }
        $s = MeetSession::find($room->sessionId);

        return $s && ! $s->endedAt ? $s : null;
    }

    /** The open session, or the one left empty a moment ago (which the next person in carries on). */
    public static function resumable(MeetRoom $room): ?MeetSession
    {
        if (! $room->sessionId) {
            return null;
        }
        $s = MeetSession::find($room->sessionId);
        if (! $s) {
            return null;
        }
        if (! $s->endedAt) {
            return $s;
        }

        return $s->endReason === 'empty' && $s->endedAt->gte(now()->subSeconds(self::RESUME_SECONDS)) ? $s : null;
    }

    /** The session the person coming in joins: the open one, the one just left empty, or a new one. */
    public static function ensure(MeetRoom $room): MeetSession
    {
        $s = self::resumable($room);
        if ($s && $s->endedAt) {
            $s->forceFill(['endedAt' => null, 'endReason' => null])->save();
        }

        return $s ?: self::open($room);
    }

    /** A new live run of the room on the owner's current plan. */
    public static function open(MeetRoom $room): MeetSession
    {
        $now = now();
        $endsAt = ($minutes = self::lengthMinutes($room)) > 0 ? $now->copy()->addMinutes($minutes) : null;

        return MeetSession::create([
            'roomId' => $room->id,
            'usersId' => $room->usersId,
            'engine' => $room->engine,
            'startedAt' => $now,
            'endsAt' => RecordedWebinars::lastsUntil($room, $endsAt),
            'peakPeople' => 0,
            'attendeeSeconds' => 0,
        ]);
    }

    /** How long one run of the room may last: the plan's meeting length; a webinar at most 480 minutes. */
    public static function lengthMinutes(MeetRoom $room): int
    {
        $owner = MeetRooms::owner($room);
        $minutes = (int) ($owner ? $owner->currentPlan() : Plans::get('free'))['maxMeetingMinutes'];

        return $room->isWebinar() ? min($minutes ?: PHP_INT_MAX, WebinarTime::pricing()['maxSessionMinutes']) : $minutes;
    }

    /**
     * Closes a session: when it ended, why, and its attendee seconds (from
     * every visit in it).
     *
     * @param  string  $reason  host | empty | time | webinarTime | finished (a pre-recorded webinar's video ended)
     */
    public static function close(MeetSession $s, string $reason, ?Carbon $at = null): void
    {
        $seconds = (int) MeetParticipant::where('sessionId', $s->id)->sum('seconds');
        MeetSession::whereKey($s->id)->whereNull('endedAt')->update([
            'endedAt' => $at ?? now(),
            'endReason' => $reason,
            'attendeeSeconds' => $seconds,
            'meteredAt' => null,
            'updated_at' => now(),
        ]);
        WebinarCast::end($s);
        RecordedWebinars::closed($s, $reason);
        $s->refresh();
    }

    public static function countPeak(MeetSession $s, int $people): void
    {
        if ($people > (int) $s->peakPeople) {
            MeetSession::whereKey($s->id)->where('peakPeople', '<', $people)->update(['peakPeople' => $people]);
            $s->peakPeople = $people;
        }
    }

    /**
     * The limits on a live session, checked on every poll. Ends the meeting
     * when one is reached.
     *
     * limit:  {reason: time|webinarTime, endsAt (ms), left (s), message} in the last 5 minutes (everyone sees it)
     * meter:  what hosts are shown (MeetMeter::forHosts)
     *
     * @param  int|null  $present  the people in now, when the caller has counted them
     * @return array{ended: string|null, limit: array<string, mixed>|null, meter: array<string, mixed>|null}
     */
    public static function check(MeetRoom $room, MeetSession $s, ?int $present = null): array
    {
        $now = now();
        $limit = null;

        if (RecordedWebinars::isRecorded($room)) {
            // a pre-recorded webinar ends with its video, and its feed is kept up to date by the people asking
            if (RecordedWebinars::finished($room, $s)) {
                MeetRooms::end($room, 'finished');

                return ['ended' => 'finished', 'limit' => null, 'meter' => null];
            }
            RecordedWebinars::tick($room, $s);
        }
        if ($s->endsAt) {
            $left = $now->diffInSeconds($s->endsAt, false);
            if ($left <= 0) {
                MeetRooms::end($room, 'time');

                return ['ended' => 'time', 'limit' => null, 'meter' => null];
            }
            if ($left <= self::WARN_SECONDS) {
                $limit = self::limit('time', $s->endsAt, 'This '.self::kind($room).' is reaching its '.self::duration(self::lengthMinutes($room)).' limit.');
            }
        }
        if (! MeetMeter::applies($room)) {
            return ['ended' => null, 'limit' => $limit, 'meter' => null];
        }

        $counting = MeetMeter::tick($room, $s, $present ?? MeetRooms::presentCount((int) $room->id));
        $meter = MeetMeter::forHosts($room, $counting);
        if ($counting === MeetMeter::WEBINAR && ($meter['webinar']['left'] ?? null) === 0) {
            if (! $s->graceAt) {
                $s->forceFill(['graceAt' => $now])->save();
            }
            $graceEnds = $s->graceAt->copy()->addMinutes(self::GRACE_MINUTES);
            if ($graceEnds->lte($now)) {
                MeetRooms::end($room, 'webinarTime');

                return ['ended' => 'webinarTime', 'limit' => null, 'meter' => null];
            }
            if (! $limit || $graceEnds->lt($s->endsAt)) {
                $limit = self::limit('webinarTime', $graceEnds, 'The host’s webinar time is used up: this webinar ends in a few minutes unless more is added.');
            }
        } elseif ($s->graceAt && ($meter['webinar']['left'] ?? 0) > 0) {
            $s->forceFill(['graceAt' => null])->save(); // more was bought
        }

        return ['ended' => null, 'limit' => $limit, 'meter' => $meter];
    }

    /** @return array{reason: string, endsAt: int, left: int, message: string} */
    private static function limit(string $reason, Carbon $endsAt, string $message): array
    {
        return ['reason' => $reason, 'endsAt' => (int) $endsAt->getTimestampMs(), 'left' => (int) ceil(now()->diffInSeconds($endsAt, false)), 'message' => $message];
    }

    private static function kind(MeetRoom $room): string
    {
        return $room->isWebinar() ? 'webinar' : 'meeting';
    }

    /** Why the meeting ended, for everyone's end screen (null: nothing special to say). */
    public static function endMessage(MeetRoom $room, ?string $reason = null): ?string
    {
        $minutes = self::lengthMinutes($room);
        if ($room->sessionId && ($session = MeetSession::whereKey($room->sessionId)->first(['endReason', 'startedAt', 'endsAt']))) {
            $reason ??= $session->endReason;
            $minutes = $session->endsAt ? (int) round($session->startedAt->diffInMinutes($session->endsAt, true)) : $minutes;
        }

        return match ($reason) {
            'time' => 'This '.self::kind($room).' reached its '.self::duration($minutes).' limit.',
            'webinarTime', 'credits', 'hours' => 'The host’s webinar time ran out, so the webinar ended. Hosts can buy more under Billing.',
            'finished' => 'The video came to its end. Thanks for watching!',
            default => null,
        };
    }

    /** 45 → "45 minutes", 240 → "4 hours", 90 → "1 hour 30 minutes". */
    public static function duration(int $minutes): string
    {
        $label = fn (int $n, string $unit): string => $n.' '.$unit.($n === 1 ? '' : 's');
        if ($minutes < 60) {
            return $label($minutes, 'minute');
        }
        $hours = $label(intdiv($minutes, 60), 'hour');

        return $minutes % 60 === 0 ? $hours : $hours.' '.$label($minutes % 60, 'minute');
    }
}
