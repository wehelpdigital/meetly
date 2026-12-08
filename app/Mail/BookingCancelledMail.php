<?php

namespace App\Mail;

use App\Models\Booking;
use App\Support\JoinBrand;
use App\Support\MeetTime;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A booking was cancelled: to the booker when the host cancelled (with a link
 * to pick another time), to the host when the booker did. $recipient is
 * guest or host.
 */
class BookingCancelledMail extends Mailable
{
    public function __construct(public Booking $booking, public string $recipient) {}

    public function envelope(): Envelope
    {
        $page = $this->booking->page;

        return new Envelope(subject: $this->recipient === 'host'
            ? 'Cancelled: '.$this->booking->name.', '.MeetTime::label($this->booking->startsAt, $page->zone(), false)
            : 'Cancelled: '.$page->title);
    }

    public function content(): Content
    {
        $page = $this->booking->page;
        $owner = $page->owner;
        $forHost = $this->recipient === 'host';
        $zone = $forHost ? $page->zone() : (MeetTime::validZone($this->booking->timezone) ?? $page->zone());

        return new Content(
            markdown: 'emails.booking-cancelled',
            with: [
                'brand' => $forHost ? null : JoinBrand::for($owner),
                'forHost' => $forHost,
                'firstName' => explode(' ', trim($forHost ? (string) $owner?->name : $this->booking->name))[0] ?: 'there',
                'hostName' => (string) ($owner?->brandSettings()['name'] ?: $owner?->name),
                'guestName' => $this->booking->name,
                'title' => $page->title,
                'when' => MeetTime::label($this->booking->startsAt, $zone),
                'rebookUrl' => ! $forHost && $page->isOpen() ? $page->publicUrl() : null,
                'bookingsUrl' => route('bookings.index'),
            ],
        );
    }
}
