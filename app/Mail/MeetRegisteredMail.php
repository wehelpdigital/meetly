<?php

namespace App\Mail;

use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Services\Meet\MeetEmails;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetRepeats;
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
 * When the host wrote their own (MeetEmails), it is that, filled in.
 */
class MeetRegisteredMail extends Mailable
{
    /** @var array{subject: string, html: string, text: string}|false|null the host's own e-mail filled in (false: the standard one) */
    private array|false|null $custom = null;

    public function __construct(public MeetRoom $room, public MeetRegistration $registration) {}

    public function envelope(): Envelope
    {
        $custom = $this->custom();

        return new Envelope(subject: $custom ? $custom['subject'] : 'You’re registered: '.$this->room->title);
    }

    public function content(): Content
    {
        if ($custom = $this->custom()) {
            return MeetEmails::content($this->room, $custom);
        }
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
                'googleUrl' => $start ? MeetTime::googleUrl($this->room->title, $start, $minutes, 'Join: '.$this->registration->joinUrl(), $this->registration->joinUrl(),
                    MeetRepeats::repeats($this->room) ? MeetRepeats::rrule(MeetRepeats::rule($this->room), $start) : null) : null,
                'repeats' => MeetRepeats::labelFor($this->room),
                'icsUrl' => $start ? route('room.registered.ics', ['code' => $this->room->code, 'token' => $this->registration->token]) : null,
                'reminders' => MeetJoinForms::remindersActive($this->room)
                    ? collect(MeetJoinForms::reminders($this->room)['offsets'])->map(fn (int $m) => MeetJoinForms::offsetLabel($m))->join(', ', ' and ')
                    : null,
            ],
        );
    }

    /** @return array{subject: string, html: string, text: string}|false */
    private function custom(): array|false
    {
        if ($this->custom === null) {
            $this->custom = MeetEmails::custom($this->room, 'confirmation')
                ? MeetEmails::render($this->room, MeetEmails::template($this->room, 'confirmation'), MeetEmails::values($this->room, $this->registration, 'confirmation'))
                : false;
        }

        return $this->custom;
    }
}
