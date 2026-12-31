<?php

namespace App\Mail;

use App\Models\Team;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** An invitation to work in someone's LemonJuice account (team accounts): the link to join. */
class TeamInviteMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Team $team, public User $owner, public string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->owner->name.' invited you to '.$this->team->name.' on LemonJuice',
            replyTo: [new Address($this->owner->email, $this->owner->name)],
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.team-invite');
    }
}
