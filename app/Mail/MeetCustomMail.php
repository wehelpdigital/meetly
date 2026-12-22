<?php

namespace App\Mail;

use App\Models\MeetRoom;
use App\Services\Meet\MeetEmails;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A meeting e-mail written in the host's words (MeetEmails), already filled
 * in: the after-the-meeting e-mails ("Thanks for coming", "Sorry we missed
 * you", kind thanks | missed, from meet:reminders) and the test the host
 * sends themself from the meeting's page (test: "[Test]" before the subject).
 * Sent at once, never queued.
 */
class MeetCustomMail extends Mailable
{
    /**
     * @param  array{subject: string, html: string, text: string}  $rendered
     */
    public function __construct(public MeetRoom $room, public string $kind, public array $rendered, public bool $test = false) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->test ? '[Test] ' : '').$this->rendered['subject']);
    }

    public function content(): Content
    {
        return MeetEmails::content($this->room, $this->rendered);
    }
}
