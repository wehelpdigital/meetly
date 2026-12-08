<?php

namespace App\Mail;

use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Services\Meet\MeetRooms;
use App\Support\JoinBrand;
use App\Support\MeetTime;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A reminder before a scheduled meeting (meet:reminders): to a registrant with
 * their personal link, or to the host (booked meetings) with the room's link.
 * Sent at once by the scheduler, never queued.
 */
class MeetReminderMail extends Mailable
{
    public function __construct(public MeetRoom $room, public int $offset, public ?MeetRegistration $registration = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Reminder: '.$this->room->title.' starts '.$this->soon());
    }

    public function content(): Content
    {
        $owner = MeetRooms::owner($this->room);
        $forHost = $this->registration === null;
        $zone = $forHost ? MeetTime::HOME : $this->registration->timezone;
        $start = $this->room->scheduledAt;

        return new Content(
            markdown: 'emails.meet-reminder',
            with: [
                'brand' => JoinBrand::for($owner),
                'forHost' => $forHost,
                'hostName' => (string) ($owner?->brandSettings()['name'] ?: $owner?->name),
                'firstName' => explode(' ', trim($forHost ? (string) $owner?->name : $this->registration->name))[0] ?: 'there',
                'title' => $this->room->title,
                'soon' => $this->soon(),
                'yourTime' => $start ? MeetTime::label($start, $zone) : null,
                'joinUrl' => $forHost ? $this->room->joinUrl() : $this->registration->joinUrl(),
                'guestName' => $forHost && $this->room->bookingId ? $this->room->registrations()->whereNull('cancelledAt')->value('name') : null,
            ],
        );
    }

    /** "in 1 hour", "tomorrow", "in 15 minutes". */
    private function soon(): string
    {
        return match ($this->offset) {
            10080 => 'in a week',
            1440 => 'tomorrow',
            180 => 'in 3 hours',
            60 => 'in 1 hour',
            15 => 'in 15 minutes',
            default => 'soon',
        };
    }
}
