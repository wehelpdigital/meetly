<?php

namespace App\Services\Bookings;

use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\MeetRoom;
use App\Services\Calendar\CalendarLinks;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The times a booking page offers, worked out in the host's time zone and
 * handed out as UTC instants (the visitor's browser shows them in its own
 * zone). A start is offered when it:
 *
 *   - falls inside that weekday's availability (the meeting ends by the range's end),
 *     on a 15-minute grid for 15-minute meetings, else 30;
 *   - is at least minNoticeMinutes from now and on a day no more than maxDaysAhead ahead;
 *   - with the page's buffer before and after, overlaps none of the host's confirmed bookings
 *     (on any of their pages), other scheduled meetings or, when they connected it, the times their
 *     Google Calendar is busy (CalendarLinks; read fresh when someone books).
 */
class BookingSlots
{
    public function __construct(private CalendarLinks $calendars) {}

    /** The widest range one call may ask for, in days. */
    public const MAX_RANGE_DAYS = 70;

    /**
     * Available starts between two dates of the host's calendar (both included).
     *
     * @return list<CarbonImmutable> in UTC, in order
     */
    public function between(BookingPage $page, string $fromDate, string $toDate, ?CarbonInterface $now = null, ?int $ignoreBookingId = null, bool $fresh = false): array
    {
        $tz = $page->zone();
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $today = $now->timezone($tz)->startOfDay();
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $fromDate, $tz) ?: $today;
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $toDate, $tz) ?: $today;
        $from = $from->max($today);
        $to = $to->min($today->addDays(max(1, $page->maxDaysAhead)))->min($from->addDays(self::MAX_RANGE_DAYS));
        if ($to->lt($from)) {
            return [];
        }

        $duration = max(5, $page->durationMinutes);
        $step = $duration <= 15 ? 15 : 30;
        $earliest = $now->addMinutes(max(0, $page->minNoticeMinutes));
        $availability = $page->availabilityArray();
        $dayKeys = array_keys(BookingPage::DAYS);

        $candidates = [];
        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $row = $availability[$dayKeys[$day->dayOfWeekIso - 1]];
            if (! $row['on']) {
                continue;
            }
            foreach ($row['ranges'] as [$start, $end]) {
                $rangeEnd = CarbonImmutable::createFromFormat('Y-m-d H:i', $day->format('Y-m-d').' '.$end, $tz);
                for ($t = CarbonImmutable::createFromFormat('Y-m-d H:i', $day->format('Y-m-d').' '.$start, $tz); $t->addMinutes($duration)->lte($rangeEnd); $t = $t->addMinutes($step)) {
                    if ($t->gte($earliest)) {
                        $candidates[] = $t->utc();
                    }
                }
            }
        }
        if ($candidates === []) {
            return [];
        }

        $last = $candidates[count($candidates) - 1];
        $busy = $this->busy($page, $candidates[0]->subDay(), $last->addDay(), $ignoreBookingId, $fresh);
        $buffer = max(0, $page->bufferMinutes);
        $out = [];
        foreach ($candidates as $start) {
            $slotFrom = $start->subMinutes($buffer)->getTimestamp();
            $slotUntil = $start->addMinutes($duration + $buffer)->getTimestamp();
            $free = true;
            foreach ($busy as [$busyFrom, $busyUntil]) {
                if ($slotFrom < $busyUntil && $slotUntil > $busyFrom) {
                    $free = false;
                    break;
                }
            }
            if ($free) {
                $out[] = $start;
            }
        }

        return $out;
    }

    /** Is this exact start still free (booking time: checked again under a lock)? */
    public function isAvailable(BookingPage $page, CarbonInterface $start, ?CarbonInterface $now = null): bool
    {
        $day = CarbonImmutable::instance($start)->timezone($page->zone())->format('Y-m-d');
        $wanted = CarbonImmutable::instance($start)->utc()->getTimestamp();
        foreach ($this->between($page, $day, $day, $now, null, true) as $slot) {
            if ($slot->getTimestamp() === $wanted) {
                return true;
            }
        }

        return false;
    }

    /**
     * The host's taken time between two instants: confirmed bookings, scheduled meetings and their Google Calendar.
     *
     * @return list<array{0: int, 1: int}> unix [from, until)
     */
    private function busy(BookingPage $page, CarbonImmutable $from, CarbonImmutable $until, ?int $ignoreBookingId, bool $fresh = false): array
    {
        $appTz = (string) config('app.timezone');
        $fromApp = $from->timezone($appTz);
        $untilApp = $until->timezone($appTz);
        $busy = [];

        Booking::query()->confirmed()
            ->where('usersId', $page->usersId)
            ->where('startsAt', '<', $untilApp)
            ->where('endsAt', '>', $fromApp)
            ->when($ignoreBookingId, fn ($q) => $q->where('id', '!=', $ignoreBookingId))
            ->get(['startsAt', 'endsAt'])
            ->each(function (Booking $b) use (&$busy) {
                $busy[] = [$b->startsAt->getTimestamp(), $b->endsAt->getTimestamp()];
            });

        MeetRoom::active()->forUser($page->usersId)
            ->whereNotNull('scheduledAt')
            ->where('scheduledAt', '<', $untilApp)
            ->where('scheduledAt', '>', $fromApp->subHours(12))
            ->get(['scheduledAt', 'durationMinutes'])
            ->each(function (MeetRoom $room) use (&$busy) {
                $busy[] = [$room->scheduledAt->getTimestamp(), $room->scheduledAt->copy()->addMinutes((int) ($room->durationMinutes ?: 60))->getTimestamp()];
            });

        // the booking itself is in their calendar too (once added): the same time, so it changes nothing
        return array_merge($busy, $this->calendars->busy((int) $page->usersId, $from, $until, $fresh));
    }
}
