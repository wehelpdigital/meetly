<?php

namespace App\Mail;

use App\Models\Booking;
use App\Services\Meet\MeetJoinForms;
use App\Support\JoinBrand;
use App\Support\MeetTime;
use App\Support\Plans;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To the booker: the time in their own time zone (and the host's), their join
 * link, calendar links and the link to cancel, in the host's brand.
 */
class BookingConfirmedMail extends Mailable
{
    public function __construct(public Booking $booking) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Booked: '.$this->booking->page->title.' with '.$this->hostName());
    }

    public function content(): Content
    {
        $page = $this->booking->page;
        $owner = $page->owner;
        $joinUrl = (string) $this->booking->registration?->joinUrl();
        $zone = MeetTime::validZone($this->booking->timezone) ?? $page->zone();

        return new Content(
            markdown: 'emails.booking-confirmed',
            with: [
                'brand' => JoinBrand::for($owner),
                'hostName' => $this->hostName(),
                'firstName' => explode(' ', trim($this->booking->name))[0] ?: 'there',
                'title' => $page->title,
                'yourTime' => MeetTime::label($this->booking->startsAt, $zone),
                'hostTime' => $zone !== $page->zone() ? MeetTime::label($this->booking->startsAt, $page->zone()) : null,
                'lengthLabel' => Plans::minutesLabel($page->durationMinutes),
                'joinUrl' => $joinUrl,
                'googleUrl' => MeetTime::googleUrl($page->title.' with '.$this->hostName(), $this->booking->startsAt, $page->durationMinutes, 'Join: '.$joinUrl, $joinUrl),
                'icsUrl' => route('book.ics', $this->booking->cancelToken),
                'manageUrl' => $this->booking->manageUrl(),
                'reminders' => collect($page->reminderOffsets())->map(fn (int $m) => MeetJoinForms::REMINDER_OFFSETS[$m])->join(', ', ' and ') ?: null,
            ],
        );
    }

    private function hostName(): string
    {
        $owner = $this->booking->page->owner;

        return (string) ($owner?->brandSettings()['name'] ?: $owner?->name);
    }
}
