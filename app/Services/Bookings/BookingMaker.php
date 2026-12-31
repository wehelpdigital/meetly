<?php

namespace App\Services\Bookings;

use App\Mail\BookingCancelledMail;
use App\Mail\BookingConfirmedMail;
use App\Mail\BookingReceivedMail;
use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Services\Calendar\CalendarLinks;
use App\Services\Crm\Crm;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetWebhooks;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Making and cancelling bookings.
 *
 * book(): under a lock on the booking page the start is checked again (no
 * double booking), then one scheduled meeting is made in the host's time
 * (MeetRoom: the page's reminders with the host reminded too, its webhook),
 * the booker's registration (their personal join link, their time zone) and
 * the booking. After the response: booking.created to the webhook, the
 * booker's confirmation and the host's "new booking" e-mail, and the booking into the host's
 * Google Calendar when they connected it (CalendarLinks).
 *
 * cancel(): by the booker (their manage link) or the host. The booking and
 * registration are marked cancelled, booking.cancelled goes to the webhook,
 * the meeting is deleted (its link stops working), the other side is told and the event comes
 * off the host's Google Calendar.
 */
class BookingMaker
{
    public function __construct(private BookingSlots $slots, private CalendarLinks $calendars) {}

    /**
     * @param  array{name: string, email: string, phone: ?string, answers: array, timezone: ?string, notes: ?string, ip: ?string, userAgent: ?string}  $guest
     * @return Booking|null null when that time was just taken
     */
    public function book(BookingPage $page, CarbonImmutable $start, array $guest): ?Booking
    {
        $booking = DB::transaction(function () use ($page, $start, $guest) {
            BookingPage::whereKey($page->id)->lockForUpdate()->first();
            if (! $this->slots->isAvailable($page, $start)) {
                return null;
            }
            $appTz = (string) config('app.timezone');
            $startsAt = $start->timezone($appTz);
            $endsAt = $startsAt->addMinutes($page->durationMinutes);
            $offsets = $page->reminderOffsets();

            $room = MeetRoom::create([
                'usersId' => $page->usersId,
                'code' => MeetRoom::newCode(),
                'title' => mb_substr($page->title.' with '.$guest['name'], 0, 150),
                'mode' => 'meeting',
                'engine' => 'p2p',
                'settings' => MeetRooms::cleanSettings([]),
                'scheduledAt' => $startsAt,
                'durationMinutes' => $page->durationMinutes,
                'reminders' => $offsets ? ['offsets' => $offsets, 'host' => true] : null,
                'webhookUrl' => $page->webhookUrl ?: null,
                'webhookSecret' => $page->webhookUrl ? $page->webhookSecret : null,
                'status' => 'idle',
                'delete_status' => 'active',
            ]);
            $registration = MeetRegistration::create([
                'roomId' => $room->id,
                'token' => MeetRegistration::newToken(),
                'name' => $guest['name'],
                'email' => $guest['email'],
                'phone' => $guest['phone'] ?? null,
                'answers' => $guest['answers'] ?? [],
                'timezone' => $guest['timezone'] ?? null,
                'source' => 'booking',
                'ip' => $guest['ip'] ?? null,
                'userAgent' => $guest['userAgent'] ?? null,
            ]);
            $booking = Booking::create([
                'bookingPageId' => $page->id,
                'usersId' => $page->usersId,
                'roomId' => $room->id,
                'registrationId' => $registration->id,
                'name' => $guest['name'],
                'email' => $guest['email'],
                'notes' => $guest['notes'] ?? null,
                'startsAt' => $startsAt,
                'endsAt' => $endsAt,
                'timezone' => $guest['timezone'] ?? null,
                'status' => 'confirmed',
                'cancelToken' => Booking::newToken(),
            ]);
            $room->forceFill(['bookingId' => $booking->id])->save();

            return $booking;
        });

        if ($booking) {
            $room = MeetRoom::find($booking->roomId);
            MeetWebhooks::send($room, 'booking.created', self::payload($booking));
            $this->calendars->booked($booking);
            Crm::later(fn () => ($registration = MeetRegistration::find($booking->registrationId)) ? Crm::booked($page, $booking, $registration) : null);
            $owner = $page->owner;
            $this->mailLater($booking->email, $booking->name, new BookingConfirmedMail($booking));
            if ($owner) {
                $this->mailLater($owner->email, $owner->name, new BookingReceivedMail($booking));
            }
        }

        return $booking;
    }

    /** @param  string  $by  guest | host */
    public function cancel(Booking $booking, string $by): bool
    {
        if (! $booking->isCancellable()) {
            return false;
        }
        DB::transaction(function () use ($booking, $by) {
            $booking->forceFill(['status' => 'cancelled', 'cancelledAt' => now(), 'cancelledBy' => $by === 'host' ? 'host' : 'guest'])->save();
            MeetRegistration::whereKey($booking->registrationId)->whereNull('cancelledAt')->update(['cancelledAt' => now()]);
        });

        Crm::later(fn () => Crm::bookingCancelled($booking));
        $this->calendars->cancelled($booking);
        $room = MeetRoom::find($booking->roomId);
        if ($room) {
            MeetWebhooks::send($room, 'booking.cancelled', self::payload($booking));
            if ($room->status === 'live' && MeetRooms::presentCount((int) $room->id) > 0) {
                MeetRooms::end($room, 'host');
            }
            $room->forceFill(['delete_status' => 'deleted'])->save();
        }

        if ($by === 'host') {
            $this->mailLater($booking->email, $booking->name, new BookingCancelledMail($booking, 'guest'));
        } elseif ($owner = $booking->owner) {
            $this->mailLater($owner->email, $owner->name, new BookingCancelledMail($booking, 'host'));
        }

        return true;
    }

    /**
     * What the webhook gets about a booking.
     *
     * @return array<string, mixed>
     */
    public static function payload(Booking $booking): array
    {
        $page = $booking->page;
        $registration = $booking->registration;

        return [
            'booking' => [
                'id' => $booking->id,
                'status' => $booking->status,
                'page' => $page ? ['slug' => $page->slug, 'title' => $page->title] : null,
                'startsAt' => $booking->startsAt->copy()->utc()->toIso8601String(),
                'endsAt' => $booking->endsAt->copy()->utc()->toIso8601String(),
                'hostTimezone' => $page?->zone(),
                'guestTimezone' => $booking->timezone,
                'notes' => $booking->notes,
                'cancelledBy' => $booking->cancelledBy,
            ],
            'registration' => $registration ? MeetWebhooks::registration($registration) : null,
        ];
    }

    /** E-mail after the response, at once (no queue worker in production), never failing the request. */
    private function mailLater(string $email, string $name, Mailable $mail): void
    {
        defer(function () use ($email, $name, $mail) {
            try {
                Mail::to($email, $name)->send($mail);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
