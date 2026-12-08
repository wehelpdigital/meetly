<?php

namespace App\Mail;

use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetRooms;
use App\Support\JoinBrand;
use App\Support\MeetTime;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "You're registered" for a scheduled meeting's join form: when (in the
 * registrant's time zone and the host's), their personal link and calendar
 * links, in the host's brand. Sent at once (not queued), after the response.
 */
class MeetRegisteredMail extends Mailable
{
    public function __construct(public MeetRoom $room, public MeetRegistration $registration) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'You’re registered: '.$this->room->title);
    }

    public function content(): Content
    {
        $owner = MeetRooms::owner($this->room);
        $minutes = (int) ($this->room->durationMinutes ?: 60);
        $start = $this->room->scheduledAt;
        $zone = $this->registration->timezone;

        return new Content(
            markdown: 'emails.meet-registered',
            with: [
                'brand' => JoinBrand::for($owner),
                'hostName' => (string) ($owner?->brandSettings()['name'] ?: $owner?->name),
                'firstName' => explode(' ', trim($this->registration->name))[0] ?: 'there',
                'title' => $this->room->title,
                'yourTime' => $start ? MeetTime::label($start, $zone) : null,
                'hostTime' => $start && (MeetTime::validZone($zone) ?? MeetTime::HOME) !== MeetTime::HOME ? MeetTime::label($start) : null,
                'joinUrl' => $this->registration->joinUrl(),
                'googleUrl' => $start ? MeetTime::googleUrl($this->room->title, $start, $minutes, 'Join: '.$this->registration->joinUrl(), $this->registration->joinUrl()) : null,
                'icsUrl' => $start ? route('room.registered.ics', ['code' => $this->room->code, 'token' => $this->registration->token]) : null,
                'reminders' => MeetJoinForms::remindersActive($this->room)
                    ? collect(MeetJoinForms::reminders($this->room)['offsets'])->map(fn ($m) => MeetJoinForms::REMINDER_OFFSETS[$m])->join(', ', ' and ')
                    : null,
            ],
        );
    }
}
