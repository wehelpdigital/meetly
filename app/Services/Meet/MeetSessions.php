<?php

namespace App\Services\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Usage\UsageMeter;
use App\Support\Credits;
use App\Support\Plans;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Live runs of a room (meet_sessions) and the owner's limits on them:
 *
 *   - a session opens when the first person comes in; endsAt = start + the
 *     plan's maxMeetingMinutes (Free: 1 hour 30 minutes), or up to
 *     plans.credits.maxSessionMinutes (480) for a room that may use credits;
 *   - it closes when the last person leaves or times out (reopened when
 *     someone is back within a minute: a reload never resets the clock), when
 *     a host ends it, or when a limit is reached; a closed run's room starts
 *     peer-to-peer again;
 *   - in its last 5 minutes every poll carries a countdown, and at endsAt the
 *     meeting ends for everyone with a friendly message;
 *   - while the room runs on LiveKit every person present spends the owner's
 *     credits, and so does a webinar's audience (a tenth as much) while the
 *     broadcast is on and more than 10 people are in: hosts see the credits
 *     left live, are warned when 10 minutes or less are left at the current
 *     burn rate, and at 0 the meeting ends after a 5-minute grace (endReason
 *     "credits"; the grace clears when credits are bought, or when the room
 *     goes back to peer-to-peer and stops spending).
 */
final class MeetSessions
{
    /** The countdown shows from this many seconds before the end. */
    public const WARN_SECONDS = 300;

    /** Minutes left at the current burn rate at which hosts are warned. */
    public const CREDITS_WARN_MINUTES = 10;

    /** How long a room on LiveKit runs on once the owner's credits are used up. */
    public const GRACE_MINUTES = 5;

    /** A session left empty this recently is carried on by the next person in. */
    public const RESUME_SECONDS = 60;

    /** How long the owner's credit picture is reused between polls (seconds). */
    public const CREDITS_CACHE = 20;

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

    /** A new live run of the room on the owner's current plan (and credits). */
    public static function open(MeetRoom $room): MeetSession
    {
        $now = now();

        return MeetSession::create([
            'roomId' => $room->id,
            'usersId' => $room->usersId,
            'engine' => $room->engine,
            'startedAt' => $now,
            'endsAt' => ($minutes = self::lengthMinutes($room)) > 0 ? $now->copy()->addMinutes($minutes) : null,
            'peakPeople' => 0,
            'attendeeSeconds' => 0,
        ]);
    }

    /** How long one run of the room may last: the plan's meeting length, or 480 minutes for a room that may use credits. */
    public static function lengthMinutes(MeetRoom $room): int
    {
        $owner = MeetRooms::owner($room);
        $minutes = (int) ($owner ? $owner->currentPlan() : Plans::get('free'))['maxMeetingMinutes'];
        if ($minutes > 0 && MeetRooms::canGrow($room)) {
            $minutes = max($minutes, (int) Credits::pricing()['maxSessionMinutes']);
        }

        return $minutes;
    }

    /**
     * The room just grew past the free size (a meeting moved to LiveKit, a
     * webinar's audience passed 10): it was made bigger with credits, so it
     * may run as long as a credit room (endsAt moves later, never earlier) and
     * the run counts as a large one.
     *
     * @param  string  $engine  livekit | watch (a webinar)
     */
    public static function grew(MeetRoom $room, MeetSession $s, string $engine = 'livekit'): void
    {
        $fields = ['engine' => $engine];
        $minutes = self::lengthMinutes($room);
        if ($s->endsAt && $minutes > 0) {
            $longest = $s->startedAt->copy()->addMinutes($minutes);
            if ($longest->gt($s->endsAt)) {
                $fields['endsAt'] = $longest;
            }
        }
        $s->forceFill($fields)->save();
    }

    /**
     * Closes a session: when it ended, why, and its attendee seconds (from
     * every visit in it). The room starts peer-to-peer again next time.
     *
     * @param  string  $reason  host | empty | time | credits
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
        MeetRoom::whereKey($s->roomId)->where('sessionId', $s->id)->where('engine', '!=', 'p2p')
            ->update(['engine' => 'p2p', 'engineAt' => now(), 'smallSince' => null, 'updated_at' => now()]);
        WebinarCast::end($s);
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
     * limit:   {reason: time|credits, endsAt (ms), left (s), message} in the last 5 minutes (everyone sees it)
     * credits: for rooms that may use credits (hosts are shown it): {left (credits, one decimal),
     *          minutesLeft, large (credits are being spent now), people, runwayMinutes (how long they last
     *          with the people present, while they are being spent), warn (10 minutes or less at this rate),
     *          grace, graceEndsAt (ms)}
     *
     * @param  int|null  $present  the people in now, when the caller has counted them
     * @return array{ended: string|null, limit: array<string, mixed>|null, credits: array<string, mixed>|null}
     */
    public static function check(MeetRoom $room, MeetSession $s, ?int $present = null): array
    {
        $now = now();
        $limit = null;
        $credits = null;

        if ($s->endsAt) {
            $left = $now->diffInSeconds($s->endsAt, false);
            if ($left <= 0) {
                MeetRooms::end($room, 'time');

                return ['ended' => 'time', 'limit' => null, 'credits' => null];
            }
            if ($left <= self::WARN_SECONDS) {
                $limit = ['reason' => 'time', 'endsAt' => $s->endsAt->getTimestampMs(), 'left' => (int) ceil($left), 'message' => self::warnMessage($room, 'time')];
            }
        }

        if ($room->isLarge() || $room->settingsArray()['useCredits']) {
            $minutesLeft = self::credits($room)['left'];
            $people = null;
            $runway = null;
            $graceEnds = null;
            if ($room->isLarge() || $room->isWebinar()) {
                $present ??= MeetRooms::presentCount((int) $room->id);
            }
            $spending = $room->isLarge() || WebinarCast::onMeter($room, $s, (int) $present);
            if ($spending) {
                $people = max(1, (int) $present);
                if ($minutesLeft <= 0) {
                    if (! $s->graceAt) {
                        $s->forceFill(['graceAt' => $now])->save();
                    }
                    $graceEnds = $s->graceAt->copy()->addMinutes(self::GRACE_MINUTES);
                    $graceLeft = $now->diffInSeconds($graceEnds, false);
                    if ($graceLeft <= 0) {
                        MeetRooms::end($room, 'credits');

                        return ['ended' => 'credits', 'limit' => null, 'credits' => null];
                    }
                    if (! $limit || $graceLeft < $limit['left']) {
                        $limit = ['reason' => 'credits', 'endsAt' => $graceEnds->getTimestampMs(), 'left' => (int) ceil($graceLeft), 'message' => self::warnMessage($room, 'credits')];
                    }
                }
                $runway = intdiv(max(0, $minutesLeft) * ($room->isWebinar() ? Credits::pricing()['viewersPerCredit'] : 1), $people);
            }
            if ($s->graceAt && ($minutesLeft > 0 || (! $spending && ! $room->isWebinar()))) {
                $s->forceFill(['graceAt' => null])->save(); // credits were bought, or nothing is being spent any more
                $graceEnds = null;
            }
            $credits = [
                'left' => Credits::fromMinutes($minutesLeft),
                'minutesLeft' => max(0, $minutesLeft),
                'large' => $spending,
                'people' => $people,
                'runwayMinutes' => $runway,
                'warn' => $runway !== null && $runway <= self::CREDITS_WARN_MINUTES,
                'grace' => $s->graceAt !== null,
                'graceEndsAt' => $graceEnds?->getTimestampMs(),
            ];
        }

        return ['ended' => null, 'limit' => $limit, 'credits' => $credits];
    }

    /**
     * The owner's credit picture, reused for a few seconds (every poll asks):
     *   can   may their rooms grow past 10 people now (UsageMeter::canUseCredits; a legacy
     *         Pro/Business plan's own large-room minutes count too, until it ends)
     *   left  minutes their credits (and any legacy allowance) still pay for
     *
     * @return array{can: bool, left: int}
     */
    public static function credits(MeetRoom $room, bool $fresh = false): array
    {
        $owner = MeetRooms::owner($room);
        if (! $owner) {
            return ['can' => false, 'left' => 0];
        }
        $key = self::creditsKey($owner);
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::CREDITS_CACHE, function () use ($owner) {
            $usage = app(UsageMeter::class);
            $left = $usage->largeRoomMinutesLeft($owner);
            $legacy = (int) $owner->currentPlan()['largeRoomMinutes'] > 0 && $owner->isPaying()
                && app(LiveKit::class)->configured() && $left > 0;

            return ['can' => $usage->canUseCredits($owner) || $legacy, 'left' => $left];
        });
    }

    /** Forgets the owner's cached credit picture (after a purchase, so a running meeting sees it at once). */
    public static function forgetCredits(User $owner): void
    {
        Cache::forget(self::creditsKey($owner));
    }

    private static function creditsKey(User $owner): string
    {
        return 'meet:credits:'.$owner->id;
    }

    /** What everyone is told in the last minutes. */
    public static function warnMessage(MeetRoom $room, string $reason): string
    {
        if ($reason === 'credits' || $reason === 'hours') {
            return 'The host’s credits have run out: this '.($room->isWebinar() ? 'webinar' : 'meeting').' ends in a few minutes unless more are added.';
        }
        $owner = MeetRooms::owner($room);
        $plan = $owner ? $owner->currentPlan() : Plans::get('free');
        $minutes = self::lengthMinutes($room);

        return $plan['key'] === 'free'
            ? 'Free meetings last '.self::duration($minutes).': this one ends soon.'
            : ($minutes === (int) $plan['maxMeetingMinutes']
                ? 'This meeting is reaching the '.self::duration($minutes).' limit of the '.$plan['name'].' plan.'
                : 'This meeting is reaching its '.self::duration($minutes).' limit.');
    }

    /** Why the meeting ended, for everyone's end screen (null: nothing special to say). */
    public static function endMessage(MeetRoom $room, ?string $reason = null): ?string
    {
        $endsAt = null;
        $startedAt = null;
        if ($room->sessionId) {
            $session = MeetSession::whereKey($room->sessionId)->first(['endReason', 'startedAt', 'endsAt']);
            $reason ??= $session?->endReason;
            [$startedAt, $endsAt] = [$session?->startedAt, $session?->endsAt];
        }
        $owner = MeetRooms::owner($room);
        $plan = $owner ? $owner->currentPlan() : Plans::get('free');
        $minutes = max(
            (int) $plan['maxMeetingMinutes'],
            $startedAt && $endsAt ? (int) round($startedAt->diffInMinutes($endsAt, true)) : 0,
        );

        return match ($reason) {
            'time' => $plan['key'] === 'free'
                ? 'Free meetings last '.self::duration($minutes).' — upgrade for longer.'
                : ($minutes === (int) $plan['maxMeetingMinutes']
                    ? 'This meeting reached the '.self::duration($minutes).' limit of the '.$plan['name'].' plan.'
                    : 'This meeting reached its '.self::duration($minutes).' limit.'),
            'credits', 'hours' => 'The host’s credits ran out, so the meeting ended. Hosts can buy more credits under Billing.',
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
