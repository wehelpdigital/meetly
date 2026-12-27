<?php

namespace App\Mail;

use App\Models\SupportMessage;
use App\Models\SupportTicket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Support answered a ticket: the reply, and a link to the thread in the app. */
class SupportReplyMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public SupportTicket $ticket, public SupportMessage $reply) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Re: '.$this->ticket->subject.($this->ticket->number ? ' ['.$this->ticket->number.']' : ''),
            replyTo: [new Address((string) config('meetly.support_email'), 'LemonJuice support')],
        );
    }

    public function content(): Content
    {
        $hasAccount = $this->ticket->user_id !== null;

        return new Content(
            markdown: 'emails.support-reply',
            with: [
                'firstName' => explode(' ', trim($this->ticket->name))[0] ?: 'there',
                'staffName' => $this->reply->name ?: 'LemonJuice support',
                'body' => $this->reply->body,
                'ticketUrl' => $hasAccount ? route('support.index', ['ticket' => $this->ticket->id]).'#ticket-'.$this->ticket->id : null,
                'number' => $this->ticket->number,
            ],
        );
    }
}
