<?php

namespace App\Services\Meet;

use App\Models\MeetRoom;
use App\Support\MeetTime;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Support\Carbon;

/**
 * Meetings and webinars that repeat: "every Friday at 3 PM" with one link.
 * The room keeps its rule (meet_rooms.repeatRule) and scheduledAt is always
 * the next date: once a date has passed, meet:repeats moves it on to the
 * following one, and the reminders start again for it (each date gets its
 * own, once).
 *
 *   freq      daily | weekdays (Monday to Friday) | weekly | biweekly (every 2 weeks) | monthly
 *   days      weekly and biweekly: the weekdays, 0 = Sunday ... 6 = Saturday (the first date's is one of them)
 *   monthly   date (the same day of the month: a month without it is left out, as calendars do) |
 *             weekday (the same weekday: "the 2nd Tuesday", or "the last Friday" from a 5th one)
 *   ends      never | count (that many dates in all, from the first one) | until (the last day, inclusive)
 *   from      the first date, Philippine time (Y-m-d H:i): the series is counted from it
 *   skips     dates left out (Y-m-d); they still count toward "after N times", as in a calendar
 *   ended     true once its last date has passed
 *
 * A date is over GRACE_MINUTES after its planned end once nobody is in (a meeting that runs late is waited
 * for, up to GIVE_UP_HOURS), or once a pre-recorded webinar's video has played.
 */
final class MeetRepeats
{
    public const FREQS = [
        'daily' => 'Every day',
        'weekdays' => 'Every weekday (Mon–Fri)',
        'weekly' => 'Every week',
        'biweekly' => 'Every 2 weeks',
        'monthly' => 'Every month',
    ];

    /** What a card's badge says. */
    public const SHORT = ['daily' => 'Daily', 'weekdays' => 'Weekdays', 'weekly' => 'Weekly', 'biweekly' => 'Every 2 weeks', 'monthly' => 'Monthly'];

    public const ENDS = ['never', 'count', 'until'];

    public const MAX_COUNT = 200;

    public const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /** A date is over this many minutes after its planned end, once nobody is in. */
    public const GRACE_MINUTES = 30;

    /** ... and this many hours after it, even if someone stayed in. */
    public const GIVE_UP_HOURS = 12;

    /** Skipped dates kept at most. */
    public const MAX_SKIPS = 60;

    /** How many days ahead the dates are looked for. */
    private const HORIZON_DAYS = 4000;

    private const ICAL_DAYS = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'];

    /**
     * The rule from the form (repeat[freq], days, monthly, ends, count, until), starting at $first; null when it
     * does not repeat. Skipped dates still to come are kept from $old.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $old  the room's rule so far
     * @return array{freq: string, days: list<int>, monthly: string, ends: string, count: ?int, until: ?string, from: string, skips: list<string>}|null
     */
    public static function fromForm(array $input, CarbonInterface $first, ?array $old = null): ?array
    {
        $freq = (string) ($input['freq'] ?? 'none');
        if (! isset(self::FREQS[$freq])) {
            return null;
        }
        $first = $first->copy()->timezone(MeetTime::HOME);
        $ends = in_array($input['ends'] ?? 'never', self::ENDS, true) ? (string) $input['ends'] : 'never';
        $days = [];
        if (in_array($freq, ['weekly', 'biweekly'], true)) {
            $days = array_values(array_unique(array_filter(array_map('intval', (array) ($input['days'] ?? [])), fn (int $d) => $d >= 0 && $d <= 6)));
            sort($days);
        }
        $firstDay = $first->format('Y-m-d');

        return [
            'freq' => $freq,
            'days' => $days,
            'monthly' => ($input['monthly'] ?? 'date') === 'weekday' ? 'weekday' : 'date',
            'ends' => $ends,
            'count' => $ends === 'count' ? max(2, min(self::MAX_COUNT, (int) ($input['count'] ?? 2))) : null,
            'until' => $ends === 'until' ? (string) ($input['until'] ?? $firstDay) : null,
            'from' => $first->format('Y-m-d H:i'),
            'skips' => array_values(array_filter((array) ($old['skips'] ?? []), fn ($d) => is_string($d) && $d > $firstDay)),
        ];
    }

    /**
     * The room's rule with every key in place, or null when it happens once (or its rule is broken).
     *
     * @return array{freq: string, days: list<int>, monthly: string, ends: string, count: ?int, until: ?string, from: string, skips: list<string>, ended?: bool}|null
     */
    public static function rule(MeetRoom $room): ?array
    {
        $rule = $room->repeatRule;
        if (! is_array($rule) || ! isset(self::FREQS[$rule['freq'] ?? '']) || ! is_string($rule['from'] ?? null)
            || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $rule['from'])) {
            return null;
        }
        $ends = in_array($rule['ends'] ?? 'never', self::ENDS, true) ? (string) $rule['ends'] : 'never';
        $until = is_string($rule['until'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rule['until']) ? $rule['until'] : null;
        $days = array_values(array_filter(array_map('intval', (array) ($rule['days'] ?? [])), fn (int $d) => $d >= 0 && $d <= 6));
        if (in_array($rule['freq'], ['weekly', 'biweekly'], true) && $days === []) {
            $days = [Carbon::createFromFormat('Y-m-d H:i', $rule['from'], MeetTime::HOME)->dayOfWeek];
        }

        return [
            'freq' => (string) $rule['freq'],
            'days' => $days,
            'monthly' => ($rule['monthly'] ?? 'date') === 'weekday' ? 'weekday' : 'date',
            'ends' => $ends === 'until' && ! $until ? 'never' : $ends,
            'count' => $ends === 'count' ? max(1, (int) ($rule['count'] ?? 1)) : null,
            'until' => $ends === 'until' ? $until : null,
            'from' => $rule['from'],
            'skips' => array_values(array_filter((array) ($rule['skips'] ?? []), fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d))),
            'ended' => (bool) ($rule['ended'] ?? false),
        ];
    }

    /** Does the room still have dates to come in a series? */
    public static function repeats(MeetRoom $room): bool
    {
        $rule = self::rule($room);

        return $rule !== null && ! $rule['ended'] && $room->scheduledAt !== null && $room->bookingId === null;
    }

    /**
     * The form's fields for an existing room (the modal's repeat block).
     *
     * @return array{freq: string, days: list<int>, monthly: string, ends: string, count: int, until: string}
     */
    public static function formFields(MeetRoom $room): array
    {
        $rule = self::repeats($room) ? self::rule($room) : null;
        $local = $room->scheduledAt?->copy()->timezone(MeetTime::HOME);

        return [
            'freq' => $rule['freq'] ?? 'none',
            'days' => $rule['days'] ?? ($local ? [$local->dayOfWeek] : []),
            'monthly' => $rule['monthly'] ?? 'date',
            'ends' => $rule['ends'] ?? 'never',
            'count' => $rule && $rule['count'] ? max(2, $rule['count'] - self::indexOf($rule, $room->scheduledAt)) : 10,
            'until' => (string) ($rule['until'] ?? ''),
        ];
    }

    // ------------------------------------------------------------------
    // Dates
    // ------------------------------------------------------------------

    /**
     * The next dates after $after (not $after itself), skipped ones left out, in the app's time zone.
     *
     * @param  array<string, mixed>  $rule
     * @return list<Carbon>
     */
    public static function datesAfter(array $rule, CarbonInterface $after, int $limit = 1): array
    {
        $out = [];
        foreach (self::sequence($rule) as $date) {
            if ($date->lte($after) || in_array($date->format('Y-m-d'), $rule['skips'], true)) {
                continue;
            }
            $out[] = $date->copy()->timezone(config('app.timezone'));
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * The room's dates to come, the next one first, with the skipped ones (so they can be brought back).
     *
     * @return list<array{at: Carbon, date: string, label: string, skipped: bool, next: bool}>
     */
    public static function upcoming(MeetRoom $room, int $limit = 8): array
    {
        $rule = self::rule($room);
        if (! $rule || ! $room->scheduledAt || $rule['ended']) {
            return [];
        }
        $now = now();
        $out = [];
        foreach (self::sequence($rule) as $date) {
            $day = $date->format('Y-m-d');
            $skipped = in_array($day, $rule['skips'], true);
            if ($skipped ? $date->lte($now) : $date->lt($room->scheduledAt)) {
                continue;
            }
            $out[] = [
                'at' => $date->copy()->timezone(config('app.timezone')),
                'date' => $day,
                'label' => $date->format('D, M j, Y · g:i A'),
                'skipped' => $skipped,
                'next' => ! $skipped && $date->eq($room->scheduledAt),
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Every date of the series in order from its first one (Philippine time), the skipped ones too.
     *
     * @param  array<string, mixed>  $rule
     * @return Generator<int, Carbon> its place in the series (0 = the first) => the date
     */
    private static function sequence(array $rule): Generator
    {
        $from = Carbon::createFromFormat('Y-m-d H:i', $rule['from'], MeetTime::HOME)->second(0);
        $until = $rule['ends'] === 'until' && $rule['until'] ? Carbon::createFromFormat('Y-m-d', $rule['until'], MeetTime::HOME)->endOfDay() : null;
        $count = $rule['ends'] === 'count' ? (int) $rule['count'] : null;
        $n = 0;
        $day = $from->copy();
        for ($i = 0; $i < self::HORIZON_DAYS; $i++) {
            if ($i > 0) {
                $day = $day->copy()->addDay();
            }
            if ($until && $day->gt($until)) {
                return;
            }
            if ($i === 0 || self::matches($rule, $from, $day)) {
                yield $n => $day->copy();
                $n++;
                if ($count !== null && $n >= $count) {
                    return;
                }
            }
        }
    }

    /** @param  array<string, mixed>  $rule */
    private static function matches(array $rule, Carbon $from, Carbon $day): bool
    {
        return match ($rule['freq']) {
            'daily' => true,
            'weekdays' => $day->isWeekday(),
            'weekly' => in_array($day->dayOfWeek, $rule['days'], true),
            'biweekly' => in_array($day->dayOfWeek, $rule['days'], true)
                && intdiv((int) round($from->copy()->startOfWeek(Carbon::MONDAY)->diffInDays($day->copy()->startOfWeek(Carbon::MONDAY), true)), 7) % 2 === 0,
            'monthly' => $rule['monthly'] === 'weekday'
                ? $day->dayOfWeek === $from->dayOfWeek && (self::nth($from) === -1 ? self::isLast($day) : self::nth($day) === self::nth($from))
                : $day->day === $from->day,
            default => false,
        };
    }

    /** 1 to 4: the 1st to 4th of its weekday in the month; -1: a 5th, always the last. */
    private static function nth(CarbonInterface $day): int
    {
        $n = intdiv($day->day - 1, 7) + 1;

        return $n >= 5 ? -1 : $n;
    }

    private static function isLast(CarbonInterface $day): bool
    {
        return $day->copy()->addDays(7)->month !== $day->month;
    }

    /**
     * The place of $date in the series (0 = the first), or the number of dates before it.
     *
     * @param  array<string, mixed>  $rule
     */
    private static function indexOf(array $rule, ?CarbonInterface $date): int
    {
        if (! $date) {
            return 0;
        }
        foreach (self::sequence($rule) as $n => $at) {
            if ($at->gte($date)) {
                return $n;
            }
        }

        return 0;
    }

    // ------------------------------------------------------------------
    // Moving on
    // ------------------------------------------------------------------

    /** Has the room's current date passed (so the next one can take its place)? */
    public static function isOver(MeetRoom $room, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        if (! $room->scheduledAt || $room->scheduledAt->gt($now)) {
            return false;
        }
        if (RecordedWebinars::isRecorded($room)) {
            return $now->gte(RecordedWebinars::endsAt($room)->addMinutes(5));
        }
        $end = $room->scheduledAt->copy()->addMinutes(max(15, (int) ($room->durationMinutes ?: 60)));
        if ($now->gte($end->copy()->addHours(self::GIVE_UP_HOURS))) {
            return true;
        }

        return $now->gte($end->copy()->addMinutes(self::GRACE_MINUTES)) && MeetSessions::current($room) === null;
    }

    /**
     * Once the room's date is over: on to the first date still to come, with its reminders to send again; or, after
     * the last one, the series is marked ended. True when something changed.
     */
    public static function advance(MeetRoom $room, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        $rule = self::rule($room);
        if (! $rule || $rule['ended'] || $room->bookingId || ! self::isOver($room, $now)) {
            return false;
        }
        $next = self::datesAfter($rule, $now->copy()->max($room->scheduledAt), 1)[0] ?? null;
        if (! $next) {
            $room->forceFill(['repeatRule' => array_merge((array) $room->repeatRule, ['ended' => true])])->save();

            return true;
        }
        $room->forceFill(['previousAt' => $room->scheduledAt, 'scheduledAt' => $next, 'remindersSent' => null])->save();
        $room->registrations()->whereNull('cancelledAt')->whereNotNull('remindersSent')->update(['remindersSent' => null]);

        return true;
    }

    /**
     * Leaves one date out of the series (or brings it back). When that changes the next date, the room moves to
     * it and its reminders start over. False when it would leave no date at all.
     */
    public static function skip(MeetRoom $room, string $date, bool $skip): bool
    {
        $rule = self::rule($room);
        if (! $rule) {
            return false;
        }
        $today = now(MeetTime::HOME)->format('Y-m-d');
        $skips = array_values(array_filter($rule['skips'], fn (string $d) => $d !== $date && $d >= $today));
        if ($skip) {
            $skips[] = $date;
        }
        sort($skips);
        $rule['skips'] = array_slice($skips, -self::MAX_SKIPS);
        unset($rule['ended']);

        $fields = ['repeatRule' => $rule];
        if ($room->scheduledAt && $room->scheduledAt->isFuture()) {
            $next = self::datesAfter($rule, now(), 1)[0] ?? null;
            if (! $next) {
                return false;
            }
            if (! $next->eq($room->scheduledAt)) {
                $fields += ['scheduledAt' => $next, 'remindersSent' => null];
            }
        }
        $room->forceFill($fields)->save();
        if (isset($fields['scheduledAt'])) {
            $room->registrations()->whereNull('cancelledAt')->whereNotNull('remindersSent')->update(['remindersSent' => null]);
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Words and calendars
    // ------------------------------------------------------------------

    /**
     * "Every Friday at 3:00 PM", "Every 2 weeks on Monday and Wednesday at 9:00 AM, 6 times",
     * "Every month on the last Friday at 7:00 PM, until Mar 31, 2027".
     *
     * @param  array<string, mixed>  $rule
     */
    public static function label(array $rule): string
    {
        $from = Carbon::createFromFormat('Y-m-d H:i', $rule['from'], MeetTime::HOME);
        $what = match ($rule['freq']) {
            'daily' => 'Every day',
            'weekdays' => 'Every weekday',
            'weekly' => 'Every '.self::dayList($rule['days']),
            'biweekly' => 'Every 2 weeks on '.self::dayList($rule['days']),
            'monthly' => 'Every month on the '.($rule['monthly'] === 'weekday' ? self::ordinal(self::nth($from)).' '.self::DAYS[$from->dayOfWeek] : $from->format('jS')),
            default => 'Repeats',
        };
        $label = $what.' at '.$from->format('g:i A');
        if ($rule['ends'] === 'count' && $rule['count']) {
            $label .= ', '.$rule['count'].' times';
        } elseif ($rule['ends'] === 'until' && $rule['until']) {
            $label .= ', until '.Carbon::createFromFormat('Y-m-d', $rule['until'], MeetTime::HOME)->format('M j, Y');
        }

        return $label;
    }

    /** The room's series in words, or null when it happens once. */
    public static function labelFor(MeetRoom $room): ?string
    {
        return self::repeats($room) ? self::label(self::rule($room)) : null;
    }

    /**
     * The calendar rule (RFC 5545) of the dates from $start on, for an .ics file or Google Calendar's "recur".
     *
     * @param  array<string, mixed>  $rule
     */
    public static function rrule(array $rule, CarbonInterface $start): string
    {
        $from = Carbon::createFromFormat('Y-m-d H:i', $rule['from'], MeetTime::HOME);
        $days = implode(',', array_map(fn (int $d) => self::ICAL_DAYS[$d], self::mondayFirst($rule['days'])));
        $parts = match ($rule['freq']) {
            'daily' => ['FREQ=DAILY'],
            'weekdays' => ['FREQ=WEEKLY', 'BYDAY=MO,TU,WE,TH,FR'],
            'weekly' => ['FREQ=WEEKLY', 'BYDAY='.$days],
            'biweekly' => ['FREQ=WEEKLY', 'INTERVAL=2', 'BYDAY='.$days, 'WKST=MO'],
            'monthly' => $rule['monthly'] === 'weekday'
                ? ['FREQ=MONTHLY', 'BYDAY='.self::nth($from).self::ICAL_DAYS[$from->dayOfWeek]]
                : ['FREQ=MONTHLY', 'BYMONTHDAY='.$from->day],
            default => ['FREQ=DAILY', 'COUNT=1'],
        };
        if ($rule['ends'] === 'count' && $rule['count']) {
            $parts[] = 'COUNT='.max(1, (int) $rule['count'] - self::indexOf($rule, $start));
        } elseif ($rule['ends'] === 'until' && $rule['until']) {
            $parts[] = 'UNTIL='.Carbon::createFromFormat('Y-m-d', $rule['until'], MeetTime::HOME)->endOfDay()->utc()->format('Ymd\THis\Z');
        }

        return implode(';', $parts);
    }

    /**
     * The skipped dates from $start on, as local times (Ymd\THis, Philippine time) for an .ics EXDATE.
     *
     * @param  array<string, mixed>  $rule
     * @return list<string>
     */
    public static function exdates(array $rule, CarbonInterface $start): array
    {
        $time = substr($rule['from'], 11);
        $first = $start->copy()->timezone(MeetTime::HOME)->format('Y-m-d');

        return array_values(array_map(
            fn (string $d) => Carbon::createFromFormat('Y-m-d H:i', $d.' '.$time, MeetTime::HOME)->format('Ymd\THis'),
            array_filter($rule['skips'], fn (string $d) => $d >= $first),
        ));
    }

    /** @param  list<int>  $days */
    private static function dayList(array $days): string
    {
        $days = self::mondayFirst($days);
        $names = count($days) > 2 ? array_map(fn (int $d) => substr(self::DAYS[$d], 0, 3), $days) : array_map(fn (int $d) => self::DAYS[$d], $days);
        if (count($names) <= 1) {
            return $names[0] ?? 'week';
        }

        return implode(', ', array_slice($names, 0, -1)).' and '.end($names);
    }

    /**
     * @param  list<int>  $days
     * @return list<int> Monday first, Sunday last
     */
    private static function mondayFirst(array $days): array
    {
        $days = array_values(array_unique($days));
        usort($days, fn (int $a, int $b) => (($a + 6) % 7) <=> (($b + 6) % 7));

        return $days;
    }

    private static function ordinal(int $n): string
    {
        return [1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', -1 => 'last'][$n] ?? $n.'th';
    }
}
