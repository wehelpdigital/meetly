<?php

namespace App\Mail;

use App\Models\Booking;
use App\Support\MeetTime;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To the host: a new booking, in the host's own time (the booking page's time
 * zone), with who booked, their answers and notes. Replying goes to the booker.
 */
class BookingReceivedMail extends Mailable
{
    public function __construct(public Booking $booking) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'New booking: '.$this->booking->name.', '.MeetTime::label($this->booking->startsAt, $this->booking->page->zone(), false),
            replyTo: [new Address($this->booking->email, $this->booking->name)],
        );
    }

    public function content(): Content
    {
        $page = $this->booking->page;
        $registration = $this->booking->registration;
        $guestZone = MeetTime::validZone($this->booking->timezone);

        return new Content(
            markdown: 'emails.booking-received',
            with: [
                'firstName' => explode(' ', trim((string) $page->owner?->name))[0] ?: 'there',
                'title' => $page->title,
                'yourTime' => MeetTime::label($this->booking->startsAt, $page->zone()),
                'guestTime' => $guestZone && $guestZone !== $page->zone() ? MeetTime::label($this->booking->startsAt, $guestZone) : null,
                'name' => $this->booking->name,
                'email' => $this->booking->email,
                'phone' => $registration?->phone,
                'answers' => $registration ? $registration->answerList() : [],
                'notes' => $this->booking->notes,
                'roomUrl' => $this->booking->room?->joinUrl(),
                'bookingsUrl' => route('bookings.index'),
            ],
        );
    }
}
