<?php

namespace App\Services\Calendar;

use App\Models\Booking;
use App\Models\CalendarLink;
use App\Models\CloudApp;
use App\Models\User;
use App\Support\MeetTime;
use App\Support\SafeErrors;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

use function Illuminate\Support\defer;

/**
 * A host's Google Calendar and their booking pages:
 *
 *   busy()       the times it is busy, for BookingSlots: read again at most every BUSY_SECONDS while people look at
 *                the page, and fresh when someone books. When Google can't be asked, the page still works from
 *                LemonJuice's own bookings and meetings, and the problem shows in Bookings.
 *   booked()     after a booking: it is added to the main calendar (no invitation is sent)
 *   cancelled()  after a cancellation: its event is taken off
 *
 * It goes through LemonJuice's Google project (CloudApp google, set up by an admin); when the project is gone or
 * another one is set up, the connection stops counting.
 */
final class CalendarLinks
{
    private const BUSY_SECONDS = 120;

    public function __construct(private GoogleCalendar $google) {}

    /** LemonJuice's Google project, when an admin has set it up. */
    public static function app(): ?CloudApp
    {
        return CloudApp::for('google');
    }

    /** The host's calendar, while it still goes through the project set up now. */
    public function link(int $userId): ?CalendarLink
    {
        $app = self::app();
        $link = $app ? CalendarLink::where('user_id', $userId)->first() : null;

        return $link && $link->client_id === $app->client_id ? $link : null;
    }

    public function connect(User $user, string $code, string $redirect): CalendarLink
    {
        $app = self::app() ?? throw new RuntimeException('Google Calendar is not available yet.');
        $got = $this->google->connect($app, $code, $redirect);
        $old = CalendarLink::where('user_id', $user->id)->first();

        $link = CalendarLink::updateOrCreate(['user_id' => $user->id], [
            'provider' => 'google',
            'client_id' => $app->client_id,
            'account_email' => $got['email'],
            'access_token' => $got['access_token'],
            'refresh_token' => $got['refresh_token'],
            'token_expires_at' => now()->addSeconds($got['expires_in']),
            'can_add_events' => $got['can_add_events'],
            'check_busy' => $old?->check_busy ?? true,
            'add_events' => $old?->add_events ?? true,
            'last_error' => null,
            'last_error_at' => null,
        ]);
        $this->forgetBusy($link);

        return $link;
    }

    public function disconnect(CalendarLink $link): void
    {
        $this->google->revoke($link);
        $link->delete();
        $this->forgetBusy($link);
    }

    /**
     * The host's busy times in Google Calendar between two instants ([] when not connected, not wanted or not
     * reachable).
     *
     * @return list<array{0: int, 1: int}> unix [from, until)
     */
    public function busy(int $userId, CarbonImmutable $from, CarbonImmutable $until, bool $fresh = false): array
    {
        $link = $this->link($userId);
        if (! $link || ! $link->check_busy) {
            return [];
        }
        $key = $this->busyKey($link).':'.$from->utc()->format('YmdH').'-'.$until->utc()->format('YmdH');
        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }
        try {
            $busy = $this->google->busy($link, self::app(), $from, $until);
            Cache::put($key, $busy, self::BUSY_SECONDS);
            if ($link->last_error !== null) {
                $link->forceFill(['last_error' => null, 'last_error_at' => null])->save();
            }

            return $busy;
        } catch (Throwable $e) {
            $this->problem($link, $e);
            // asked again in a minute, not on every look at the page
            Cache::put($key, [], 60);

            return [];
        }
    }

    /** After the response: a new booking goes into the host's calendar. */
    public function booked(Booking $booking): void
    {
        defer(function () use ($booking) {
            $link = $this->link((int) $booking->usersId);
            if (! $link || ! $link->addsEvents()) {
                return;
            }
            try {
                $page = $booking->page;
                $room = $booking->room;
                $zone = $page?->zone() ?? MeetTime::HOME;
                $join = $room ? $room->joinUrl() : '';
                $id = $this->google->addEvent($link, self::app(), [
                    'summary' => ($page ? $page->title.' with ' : 'Booking with ').$booking->name,
                    'description' => implode("\n", array_filter([
                        'Booked on your LemonJuice booking page'.($page ? ' “'.$page->title.'”' : '').'.',
                        'With: '.$booking->name.' <'.$booking->email.'>',
                        $booking->notes ? 'Notes: '.$booking->notes : null,
                        $join ? 'Join: '.$join : null,
                        'Manage it in LemonJuice: '.route('bookings.index'),
                    ])),
                    'location' => $join,
                    'start' => CarbonImmutable::instance($booking->startsAt),
                    'end' => CarbonImmutable::instance($booking->endsAt),
                    'zone' => $zone,
                ]);
                $booking->forceFill(['calendarEventId' => $id])->save();
                $this->forgetBusy($link);
            } catch (Throwable $e) {
                $this->problem($link, $e);
            }
        });
    }

    /** After the response: a cancelled booking comes off the host's calendar. */
    public function cancelled(Booking $booking): void
    {
        if (! $booking->calendarEventId) {
            return;
        }
        defer(function () use ($booking) {
            $link = $this->link((int) $booking->usersId);
            if (! $link) {
                return;
            }
            try {
                $this->google->removeEvent($link, self::app(), (string) $booking->calendarEventId);
                $booking->forceFill(['calendarEventId' => null])->save();
                $this->forgetBusy($link);
            } catch (Throwable $e) {
                $this->problem($link, $e);
            }
        });
    }

    // ------------------------------------------------------------------

    private function busyKey(CalendarLink $link): string
    {
        return 'calendar.busy.'.$link->id.'.'.(int) Cache::get('calendar.busy.v.'.$link->id, 0);
    }

    /** The calendar changed (a booking added or taken off, connected again): busy times are read afresh. */
    private function forgetBusy(CalendarLink $link): void
    {
        Cache::forever('calendar.busy.v.'.$link->id, (int) Cache::get('calendar.busy.v.'.$link->id, 0) + 1);
    }

    private function problem(CalendarLink $link, Throwable $e): void
    {
        // only LemonJuice's own messages reach the screen (a database error carries SQL)
        $own = SafeErrors::isOwn($e);
        $message = $own ? $e->getMessage() : 'Google Calendar could not be reached.';
        if ($link->last_error !== $message || ! $link->last_error_at?->gt(now()->subMinutes(10))) {
            $link->forceFill(['last_error' => mb_substr($message, 0, 500), 'last_error_at' => now()])->save();
        }
        if (! $own) {
            report($e);
        }
    }
}
