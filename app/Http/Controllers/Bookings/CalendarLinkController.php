<?php

namespace App\Http\Controllers\Bookings;

use App\Http\Controllers\Controller;
use App\Models\CalendarLink;
use App\Services\Calendar\CalendarLinks;
use App\Services\Calendar\GoogleCalendar;
use App\Support\SafeErrors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * Bookings › Google Calendar: the host's calendar for their booking pages (CalendarLinks).
 *
 *   connect / callback  Google's sign-in (bookings.calendar.callback is a redirect address an admin pastes into
 *                       Google, /admin/cloud: never change it)
 *   update              skip busy times, add bookings to the calendar
 *   destroy             disconnects (LemonJuice's access ends; events already added stay)
 */
class CalendarLinkController extends Controller
{
    public function __construct(private CalendarLinks $calendars, private GoogleCalendar $google) {}

    public function connect(Request $request): RedirectResponse
    {
        if ($request->user()->isSuspended()) {
            return $this->back()->with('error', 'Your account is on hold, so you can’t connect a calendar right now.');
        }
        $app = CalendarLinks::app();
        if (! $app) {
            return $this->back()->with('error', 'Google Calendar is not available yet.');
        }
        $state = Str::random(40);
        $request->session()->put('calendar.state', $state);

        return redirect()->away($this->google->connectUrl($app, route('bookings.calendar.callback'), $state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $state = $request->session()->pull('calendar.state');
        if (! is_string($state) || ! is_string($request->query('state')) || ! hash_equals($state, $request->query('state'))) {
            return $this->back()->with('error', 'That sign-in took too long or was started elsewhere. Press Connect again.');
        }
        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            return $this->back()->with('error', 'Google Calendar was not connected: LemonJuice needs your permission to see when you are busy.');
        }
        try {
            $link = $this->calendars->connect($request->user(), $code, route('bookings.calendar.callback'));
        } catch (Throwable $e) {
            return $this->back()->with('error', SafeErrors::say($e, 'Google Calendar could not be connected. Try again in a moment.'));
        }

        return $this->back()->with('success', 'Connected Google Calendar'.($link->account_email ? ' ('.$link->account_email.')' : '').'. Your booking pages now skip the times you are busy'
            .($link->can_add_events ? ', and new bookings go into your calendar.' : '. Bookings are not added to it: Google was not allowed to.'));
    }

    public function update(Request $request): RedirectResponse
    {
        $link = $this->calendars->link($request->user()->id);
        if (! $link) {
            return $this->back()->with('error', 'Connect Google Calendar first.');
        }
        $link->forceFill(['check_busy' => $request->boolean('check_busy'), 'add_events' => $request->boolean('add_events')])->save();

        return $this->back()->with('success', 'Saved.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $link = CalendarLink::where('user_id', $request->user()->id)->first();
        if ($link) {
            $this->calendars->disconnect($link);
        }

        return $this->back()->with('success', 'Google Calendar is disconnected. Bookings already in it stay there.');
    }

    private function back(): RedirectResponse
    {
        return redirect()->to(route('bookings.index').'#calendar');
    }
}
