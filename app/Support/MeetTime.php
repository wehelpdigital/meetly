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

    /** Google Calendar's "add event" link. */
    public static function googleUrl(string $title, CarbonInterface $start, int $minutes, string $details = '', string $location = ''): string
    {
        $fmt = fn (CarbonInterface $t) => $t->copy()->utc()->format('Ymd\THis\Z');

        return 'https://calendar.google.com/calendar/render?'.http_build_query([
            'action' => 'TEMPLATE',
            'text' => $title,
            'dates' => $fmt($start).'/'.$fmt($start->copy()->addMinutes(max(15, $minutes))),
            'details' => $details,
            'location' => $location,
        ]);
    }

    /** One event as an .ics file (Apple Calendar, Outlook). */
    public static function ics(string $uid, string $title, CarbonInterface $start, int $minutes, string $description = '', string $url = ''): string
    {
        $fmt = fn (CarbonInterface $t) => $t->copy()->utc()->format('Ymd\THis\Z');
        $esc = fn (string $s) => str_replace(['\\', ';', ',', "\r\n", "\n"], ['\\\\', '\;', '\,', '\n', '\n'], $s);
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Meetly//Meetings//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:'.$uid.'@meetly',
            'DTSTAMP:'.$fmt(now()),
            'DTSTART:'.$fmt($start),
            'DTEND:'.$fmt($start->copy()->addMinutes(max(15, $minutes))),
            'SUMMARY:'.$esc($title),
            'DESCRIPTION:'.$esc($description),
            'LOCATION:'.$esc($url),
            'URL:'.$url,
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode("\r\n", $lines)."\r\n";
    }
}
