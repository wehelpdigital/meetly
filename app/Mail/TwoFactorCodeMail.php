<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A two-step sign-in code (App\Services\Account\TwoFactor): to sign in, or to turn codes by e-mail on.
 * Sent at once, never queued: the person is waiting for it.
 */
class TwoFactorCodeMail extends Mailable
{
    public function __construct(public User $user, public string $code, public int $minutes, public string $purpose) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->code.' is your LemonJuice code');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.two-factor-code',
            with: [
                'firstName' => $this->user->firstName(),
                'setup' => $this->purpose === 'setup',
                'supportEmail' => (string) config('meetly.support_email'),
            ],
        );
    }
}
