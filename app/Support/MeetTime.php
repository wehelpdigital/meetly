<?php

namespace App\Support;

use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Support\Str;

/**
 * Dates for people in other time zones: a meeting is set in the host's time
 * (Philippine time by default) and shown to each guest in their own, with
 * "Add to calendar" links (Google Calendar, an .ics file).
 */
final class MeetTime
{
    public const HOME = 'Asia/Manila';

    /** A real time zone name (as a browser's Intl API gives it), or null. */
    public static function validZone(mixed $tz): ?string
    {
        return is_string($tz) && $tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true) ? $tz : null;
    }

    /** "Philippine time", "Los Angeles time", "Dubai time". */
    public static function zoneName(?string $tz): string
    {
        $tz = self::validZone($tz) ?? self::HOME;
        if ($tz === self::HOME) {
            return 'Philippine time';
        }
        if ($tz === 'UTC') {
            return 'UTC';
        }

        return str_replace('_', ' ', Str::afterLast($tz, '/')).' time';
    }

    /** "Thu, Dec 11, 2026 · 7:00 PM" in $tz. */
    public static function label(CarbonInterface $at, ?string $tz = null, bool $withZone = true): string
    {
        $tz = self::validZone($tz) ?? self::HOME;
        $local = $at->copy()->timezone($tz);

        return $local->format('D, M j, Y · g:i A').($withZone ? ' ('.self::zoneName($tz).')' : '');
    }

    /** Google Calendar's "add event" link; $rrule (MeetRepeats::rrule) makes it a repeating one, in Philippine time. */
    public static function googleUrl(string $title, CarbonInterface $start, int $minutes, string $details = '', string $location = '', ?string $rrule = null): string
    {
        $fmt = fn (CarbonInterface $t) => $t->copy()->utc()->format('Ymd\THis\Z');

        return 'https://calendar.google.com/calendar/render?'.http_build_query(array_filter([
            'action' => 'TEMPLATE',
            'text' => $title,
            'dates' => $fmt($start).'/'.$fmt($start->copy()->addMinutes(max(15, $minutes))),
            'details' => $details,
            'location' => $location,
            'recur' => $rrule ? 'RRULE:'.$rrule : null,
            'ctz' => $rrule ? self::HOME : null,
        ], fn ($v) => $v !== null));
    }

    /**
     * One event as an .ics file (Apple Calendar, Outlook). With $rrule (MeetRepeats::rrule) it repeats: its times are
     * then in Philippine time (TZID, so "every Friday" stays Friday wherever the calendar is), and $exdates
     * (local Ymd\THis) are the dates left out.
     *
     * @param  list<string>  $exdates
     */
    public static function ics(string $uid, string $title, CarbonInterface $start, int $minutes, string $description = '', string $url = '', ?string $rrule = null, array $exdates = []): string
    {
        $fmt = fn (CarbonInterface $t) => $t->copy()->utc()->format('Ymd\THis\Z');
        $local = fn (CarbonInterface $t) => $t->copy()->timezone(self::HOME)->format('Ymd\THis');
        $esc = fn (string $s) => str_replace(['\\', ';', ',', "\r\n", "\n"], ['\\\\', '\;', '\,', '\n', '\n'], $s);
        $end = $start->copy()->addMinutes(max(15, $minutes));
        $zone = $rrule ? [
            'BEGIN:VTIMEZONE',
            'TZID:'.self::HOME,
            'BEGIN:STANDARD',
            'DTSTART:19700101T000000',
            'TZOFFSETFROM:+0800',
            'TZOFFSETTO:+0800',
            'TZNAME:PHT',
            'END:STANDARD',
            'END:VTIMEZONE',
        ] : [];
        $when = $rrule ? array_merge([
            'DTSTART;TZID='.self::HOME.':'.$local($start),
            'DTEND;TZID='.self::HOME.':'.$local($end),
            'RRULE:'.$rrule,
        ], $exdates ? ['EXDATE;TZID='.self::HOME.':'.implode(',', $exdates)] : []) : [
            'DTSTART:'.$fmt($start),
            'DTEND:'.$fmt($end),
        ];
        $lines = array_merge([
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//LemonJuice.io//Meetings//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
        ], $zone, [
            'BEGIN:VEVENT',
            'UID:'.$uid.'@meetly',
            'DTSTAMP:'.$fmt(now()),
        ], $when, [
            'SUMMARY:'.$esc($title),
            'DESCRIPTION:'.$esc($description),
            'LOCATION:'.$esc($url),
            'URL:'.$url,
            'END:VEVENT',
            'END:VCALENDAR',
        ]);

        return implode("\r\n", $lines)."\r\n";
    }
}
