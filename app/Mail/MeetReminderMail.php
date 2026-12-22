<?php

namespace App\Mail;

use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Services\Meet\MeetEmails;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetRooms;
use App\Support\JoinBrand;
use App\Support\MeetTime;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A reminder before a scheduled meeting (meet:reminders): to a registrant with
 * their personal link, or to the host (booked meetings) with the room's link.
 * Sent at once by the scheduler, never queued. When the host wrote their own
 * for this reminder (MeetEmails), a registrant gets that, filled in.
 */
class MeetReminderMail extends Mailable
{
    /** @var array{subject: string, html: string, text: string}|false|null the host's own e-mail filled in (false: the standard one) */
    private array|false|null $custom = null;

    public function __construct(public MeetRoom $room, public int $offset, public ?MeetRegistration $registration = null) {}

    public function envelope(): Envelope
    {
        $custom = $this->custom();

        return new Envelope(subject: $custom ? $custom['subject'] : 'Reminder: '.$this->room->title.' starts '.$this->soon());
    }

    public function content(): Content
    {
        if ($custom = $this->custom()) {
            return MeetEmails::content($this->room, $custom);
        }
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

    /** "in 1 hour", "tomorrow", "in 15 minutes", "in 2 days". */
    private function soon(): string
    {
        return $this->offset > 0 ? MeetJoinForms::soonLabel($this->offset) : 'soon';
    }

    /** @return array{subject: string, html: string, text: string}|false */
    private function custom(): array|false
    {
        if ($this->custom === null) {
            $this->custom = $this->registration && MeetEmails::custom($this->room, 'reminder', $this->offset)
                ? MeetEmails::render($this->room, MeetEmails::template($this->room, 'reminder', $this->offset), MeetEmails::values($this->room, $this->registration, 'reminder', $this->offset))
                : false;
        }

        return $this->custom;
    }
}
