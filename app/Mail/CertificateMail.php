<?php

namespace App\Mail;

use App\Models\Certificate;
use App\Support\JoinBrand;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A certificate of attendance, in the host's brand: its link (/c/{code}),
 * where the person sees it, prints it or saves it as a PDF. Sent at once.
 */
class CertificateMail extends Mailable
{
    public function __construct(public Certificate $certificate) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your certificate: '.$this->certificate->event);
    }

    public function content(): Content
    {
        $owner = $this->certificate->user;

        return new Content(
            markdown: 'emails.certificate',
            with: [
                'brand' => JoinBrand::for($owner),
                'hostName' => (string) ($owner?->brandSettings()['name'] ?: $owner?->name),
                'firstName' => explode(' ', trim($this->certificate->name))[0] ?: 'there',
                'event' => $this->certificate->event,
                'date' => $this->certificate->held_on->format('F j, Y'),
                'url' => $this->certificate->url(),
                'code' => $this->certificate->code,
            ],
        );
    }
}
