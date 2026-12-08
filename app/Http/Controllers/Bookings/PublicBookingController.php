<?php

namespace App\Http\Controllers\Bookings;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingPage;
use App\Services\Bookings\BookingMaker;
use App\Services\Bookings\BookingSlots;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetRooms;
use App\Support\JoinBrand;
use App\Support\MeetTime;
use App\Support\Plans;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * A host's booking page and the booker's own page (no login, never in search):
 *
 *   show    GET  /book/{slug}                    the page in the host's brand: a month, the free times of a day
 *                                                 in the visitor's time zone (they can pick another), the form
 *   slots   GET  /book/{slug}/slots?from=&to=    free starts (UTC ms) between two dates of the host's calendar
 *   store   POST /book/{slug}                    books the time (checked again under a lock), then the booker's page
 *                                                 (or the host's thank-you link)
 *   manage  GET  /book/manage/{token}            the booker's page: when, join link, add to calendar, cancel
 *   cancel  POST /book/manage/{token}/cancel     the booker cancels
 *   ics     GET  /book/manage/{token}/ics        the booking as a calendar file
 *
 * A page whose owner's plan no longer includes booking pages, or that is
 * switched off or deleted, says it isn't taking bookings.
 */
class PublicBookingController extends Controller
{
    public function __construct(private BookingSlots $slots, private BookingMaker $maker) {}

    public function show(string $slug): Response|View
    {
        $page = $this->page($slug);
        if (! $page || ! $page->isOpen()) {
            return $this->closed($page);
        }
        $owner = $page->owner;

        return view('bookings.public', [
            'page' => $page,
            'brand' => JoinBrand::for($owner),
            'hostName' => (string) ($owner->brandSettings()['name'] ?: $owner->name),
            'form' => $page->form(),
            'lengthLabel' => Plans::minutesLabel($page->durationMinutes),
            'zones' => BookingPage::TIMEZONES,
        ]);
    }

    public function slots(Request $request, string $slug): JsonResponse
    {
        $page = $this->page($slug);
        if (! $page || ! $page->isOpen()) {
            return response()->json(['message' => 'This booking page isn’t taking bookings right now.'], 404);
        }
        $data = Validator::make($request->query(), [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();

        return response()->json([
            'slots' => array_map(fn (CarbonImmutable $t) => $t->getTimestampMs(), $this->slots->between($page, $data['from'], $data['to'])),
            'timezone' => $page->zone(),
            'duration' => $page->durationMinutes,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, string $slug): Response|RedirectResponse
    {
        $page = $this->page($slug);
        if (! $page || ! $page->isOpen()) {
            return $this->closed($page);
        }
        // a bot filled in the hidden field: say nothing, keep nothing
        if (filled($request->input('website'))) {
            return redirect()->route('book.show', $page->slug);
        }

        $form = $page->form();
        [$messages, $attributes] = MeetJoinForms::messages($form);
        $data = Validator::make($request->all(), MeetJoinForms::rules($form) + [
            'start' => ['required', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], $messages + ['start.required' => 'Pick a time first.'], $attributes)->validate();

        $booking = $this->maker->book($page, CarbonImmutable::createFromTimestampMs((int) $data['start'], 'UTC'), [
            'name' => MeetRooms::clean($data['name'], 80),
            'email' => mb_strtolower(trim($data['email'])),
            'phone' => $form['phone'] === 'off' ? null : (MeetRooms::clean($data['phone'] ?? '', 40) ?: null),
            'answers' => MeetJoinForms::answers($form, (array) $request->input('answers', [])),
            'timezone' => MeetTime::validZone($data['tz'] ?? null),
            'notes' => MeetRooms::clean($data['notes'] ?? '', 2000, true) ?: null,
            'ip' => $request->ip(),
            'userAgent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);
        if (! $booking) {
            return back()->withInput()->withErrors(['start' => 'Sorry, that time was just taken. Please pick another one.']);
        }

        if ($page->redirectUrl) {
            return redirect()->away($page->redirectUrl);
        }

        return redirect()->route('book.manage', $booking->cancelToken)->with('booked', true);
    }

    public function manage(string $token): Response|View
    {
        $booking = $this->booking($token);
        $page = $booking->page;
        $owner = $page->owner;
        $zone = MeetTime::validZone($booking->timezone) ?? $page->zone();
        $joinUrl = $booking->registration?->room ? $booking->registration->joinUrl() : '';
        $hostName = (string) ($owner?->brandSettings()['name'] ?: $owner?->name);

        return view('bookings.manage', [
            'booking' => $booking,
            'page' => $page,
            'brand' => JoinBrand::for($owner),
            'hostName' => $hostName,
            'whenLabel' => MeetTime::label($booking->startsAt, $zone),
            'hostWhenLabel' => $zone !== $page->zone() ? MeetTime::label($booking->startsAt, $page->zone()) : null,
            'lengthLabel' => Plans::minutesLabel($page->durationMinutes),
            'joinUrl' => $joinUrl,
            'googleUrl' => MeetTime::googleUrl($page->title.' with '.$hostName, $booking->startsAt, $page->durationMinutes, 'Join: '.$joinUrl, $joinUrl),
            'icsUrl' => route('book.ics', $booking->cancelToken),
            'rebookUrl' => $page->isOpen() ? $page->publicUrl() : null,
        ]);
    }

    public function cancel(string $token): RedirectResponse
    {
        $booking = $this->booking($token);
        if (! $this->maker->cancel($booking, 'guest')) {
            return redirect()->route('book.manage', $token)->with('error', 'This booking can’t be cancelled any more.');
        }

        return redirect()->route('book.manage', $token)->with('success', 'Your booking is cancelled. We let the host know.');
    }

    public function ics(string $token): Response
    {
        $booking = $this->booking($token);
        abort_unless($booking->isConfirmed(), 404);
        $page = $booking->page;
        $joinUrl = $booking->registration?->room ? $booking->registration->joinUrl() : '';
        $body = MeetTime::ics('booking-'.$booking->id, $page->title, $booking->startsAt, $page->durationMinutes, 'Join: '.$joinUrl, $joinUrl);

        return response($body, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="booking-'.$booking->id.'.ics"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    // ------------------------------------------------------------------

    private function page(string $slug): ?BookingPage
    {
        return BookingPage::active()->where('slug', strtolower($slug))->with('owner')->first();
    }

    private function booking(string $token): Booking
    {
        return Booking::where('cancelToken', $token)->with(['page.owner', 'registration.room'])->firstOrFail();
    }

    private function closed(?BookingPage $page): Response
    {
        return response()->view('bookings.closed', [
            'brand' => $page && $page->delete_status === 'active' ? JoinBrand::for($page->owner) : null,
        ], 404);
    }
}
