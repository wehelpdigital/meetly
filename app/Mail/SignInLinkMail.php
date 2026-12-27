<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** A one-time sign-in link support sent (signed, good for $minutes, works once). */
class SignInLinkMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public User $user, public string $url, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your LemonJuice sign-in link');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.sign-in-link',
            with: ['firstName' => $this->user->firstName()],
        );
    }
}
