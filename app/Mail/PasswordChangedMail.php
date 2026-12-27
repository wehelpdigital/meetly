<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** "Your password was changed" after support set a new one (never the password itself). */
class PasswordChangedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public User $user) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your LemonJuice password was changed',
            replyTo: [new Address((string) config('meetly.support_email'), 'LemonJuice support')],
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.password-changed',
            with: [
                'firstName' => $this->user->firstName(),
                'loginUrl' => route('login'),
                'supportEmail' => (string) config('meetly.support_email'),
            ],
        );
    }
}
