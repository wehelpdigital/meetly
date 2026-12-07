<?php

namespace App\Services\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Services\Usage\UsageMeter;
use App\Support\Plans;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Live runs of a room (meet_sessions) and the owner's plan limits on them:
 *
 *   - a session opens when the first person comes in; endsAt = start + the
 *     plan's maxMeetingMinutes (Free: 45 minutes);
 *   - it closes when the last person leaves or times out (reopened when
 *     someone is back within a minute: a reload never resets the clock), when
 *     a host ends it, or when a limit is reached;
 *   - in its last 5 minutes every poll carries a countdown, and at endsAt the
 *     meeting ends for everyone with a friendly message;
 *   - large (LiveKit) rooms also spend the owner's large-room minutes: the
 *     host is warned at 10 minutes left, and at 0 the meeting ends after a
 *     5-minute grace (cleared again if hours are bought in the meantime).
 */
final class MeetSessions
{
    /** The countdown shows from this many seconds before the end. */
    public const WARN_SECONDS = 300;

    /** Large-room minutes at which the host is warned. */
    public const HOURS_WARN_MINUTES = 10;

    /** How long a large room runs on once the owner's minutes are used up. */
    public const GRACE_MINUTES = 5;

    /** A session left empty this recently is carried on by the next person in. */
    public const RESUME_SECONDS = 60;

    /** How long the owner's large-room minutes left are reused between polls (seconds). */
    public const HOURS_CACHE = 20;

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
        $owner = MeetRooms::owner($room);
        $minutes = $owner ? (int) $owner->currentPlan()['maxMeetingMinutes'] : 45;
        $now = now();

        return MeetSession::create([
            'roomId' => $room->id,
            'usersId' => $room->usersId,
            'engine' => $room->engine,
            'startedAt' => $now,
            'endsAt' => $minutes > 0 ? $now->copy()->addMinutes($minutes) : null,
            'peakPeople' => 0,
            'attendeeSeconds' => 0,
        ]);
    }

    /**
     * Closes a session: when it ended, why, and its attendee seconds (from
     * every visit in it).
     *
     * @param  string  $reason  host | empty | time | hours
     */
    public static function close(MeetSession $s, string $reason, ?Carbon $at = null): void
    {
        $seconds = (int) MeetParticipant::where('sessionId', $s->id)->sum('seconds');
        MeetSession::whereKey($s->id)->whereNull('endedAt')->update([
            'endedAt' => $at ?? now(),
            'endReason' => $reason,
            'attendeeSeconds' => $seconds,
            'updated_at' => now(),
        ]);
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
     * @return array{ended: string|null, limit: array|null, hours: array|null}
     *                                                                         limit: {reason: time|hours, endsAt (ms), left (s), message} in the last 5 minutes
     *                                                                         hours: {left (minutes), grace: bool} for large rooms (hosts are shown it)
     */
    public static function check(MeetRoom $room, MeetSession $s): array
    {
        $now = now();
        $limit = null;
        $hours = null;

        if ($s->endsAt) {
            $left = $now->diffInSeconds($s->endsAt, false);
            if ($left <= 0) {
                MeetRooms::end($room, 'time');

                return ['ended' => 'time', 'limit' => null, 'hours' => null];
            }
            if ($left <= self::WARN_SECONDS) {
                $limit = ['reason' => 'time', 'endsAt' => $s->endsAt->getTimestampMs(), 'left' => (int) ceil($left), 'message' => self::warnMessage($room, 'time')];
            }
        }

        if ($room->isLarge()) {
            $minutesLeft = self::largeRoomMinutesLeft($room);
            if ($minutesLeft <= 0) {
                if (! $s->graceAt) {
                    $s->forceFill(['graceAt' => $now])->save();
                }
                $graceEnds = $s->graceAt->copy()->addMinutes(self::GRACE_MINUTES);
                $graceLeft = $now->diffInSeconds($graceEnds, false);
                if ($graceLeft <= 0) {
                    MeetRooms::end($room, 'hours');

                    return ['ended' => 'hours', 'limit' => null, 'hours' => null];
                }
                if (! $limit || $graceLeft < $limit['left']) {
                    $limit = ['reason' => 'hours', 'endsAt' => $graceEnds->getTimestampMs(), 'left' => (int) ceil($graceLeft), 'message' => self::warnMessage($room, 'hours')];
                }
            } elseif ($s->graceAt) {
                $s->forceFill(['graceAt' => null])->save(); // hours were bought: carry on
            }
            $hours = ['left' => $minutesLeft, 'grace' => $s->graceAt !== null];
        }

        return ['ended' => null, 'limit' => $limit, 'hours' => $hours];
    }

    /** The owner's large-room minutes left (reused for a few seconds: every poll asks). */
    public static function largeRoomMinutesLeft(MeetRoom $room, bool $fresh = false): int
    {
        $owner = MeetRooms::owner($room);
        if (! $owner) {
            return 0;
        }
        $key = 'meet:lr:'.$owner->id;
        if ($fresh) {
            Cache::forget($key);
        }

        return (int) Cache::remember($key, self::HOURS_CACHE, fn () => app(UsageMeter::class)->largeRoomMinutesLeft($owner));
    }

    /** What everyone is told in the last minutes. */
    public static function warnMessage(MeetRoom $room, string $reason): string
    {
        if ($reason === 'hours') {
            return 'The host’s large-room hours have run out: this meeting ends in a few minutes.';
        }
        $owner = MeetRooms::owner($room);
        $plan = $owner ? $owner->currentPlan() : Plans::get('free');

        return $plan['key'] === 'free'
            ? 'Free meetings last '.self::duration((int) $plan['maxMeetingMinutes']).': this one ends soon.'
            : 'This meeting is reaching the '.self::duration((int) $plan['maxMeetingMinutes']).' limit of the '.$plan['name'].' plan.';
    }

    /** Why the meeting ended, for everyone's end screen (null: nothing special to say). */
    public static function endMessage(MeetRoom $room, ?string $reason = null): ?string
    {
        if ($reason === null && $room->sessionId) {
            $reason = MeetSession::whereKey($room->sessionId)->value('endReason');
        }
        $owner = MeetRooms::owner($room);
        $plan = $owner ? $owner->currentPlan() : Plans::get('free');

        return match ($reason) {
            'time' => $plan['key'] === 'free'
                ? 'Free meetings last '.self::duration((int) $plan['maxMeetingMinutes']).' — upgrade for longer.'
                : 'This meeting reached the '.self::duration((int) $plan['maxMeetingMinutes']).' limit of the '.$plan['name'].' plan.',
            'hours' => 'The host’s large-room hours ran out, so the meeting ended. More hours can be added under Billing.',
            default => null,
        };
    }

    /** 45 → "45 minutes", 240 → "4 hours", 90 → "90 minutes". */
    public static function duration(int $minutes): string
    {
        if ($minutes >= 60 && $minutes % 60 === 0) {
            $hours = intdiv($minutes, 60);

            return $hours.' '.($hours === 1 ? 'hour' : 'hours');
        }

        return $minutes.' '.($minutes === 1 ? 'minute' : 'minutes');
    }
}
