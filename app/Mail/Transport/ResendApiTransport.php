<?php

namespace App\Mail\Transport;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * Sends e-mail through Resend's HTTP API (POST https://api.resend.com/emails)
 * with Laravel's HTTP client, so no Resend package is needed. Registered as
 * the "resend" mail transport (AppServiceProvider): MAIL_MAILER=resend and
 * RESEND_API_KEY=re_... turn it on. Attachments go as base64 with their file
 * name; a refusal from Resend (or no answer) is a TransportException, like any
 * other mailer's failure.
 */
class ResendApiTransport extends AbstractTransport
{
    public const ENDPOINT = 'https://api.resend.com/emails';

    /** Headers Resend takes as fields of its own, not as extra headers. */
    private const OWN_HEADERS = ['from', 'to', 'cc', 'bcc', 'reply-to', 'sender', 'subject', 'content-type', 'mime-version', 'date', 'message-id'];

    public function __construct(private string $key, private int $timeout = 15)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if (trim($this->key) === '') {
            throw new TransportException('Resend needs an API key: set RESEND_API_KEY.');
        }
        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $envelope = $message->getEnvelope();

        try {
            $response = Http::withToken($this->key)
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeout)
                ->post(self::ENDPOINT, $this->payload($email, $envelope));
        } catch (ConnectionException $e) {
            throw new TransportException('Resend could not be reached: '.$e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new TransportException(sprintf('Resend did not send the e-mail (%d): %s', $response->status(), (string) ($response->json('message') ?? $response->body())));
        }

        $id = (string) $response->json('id', '');
        if ($id !== '') {
            $message->setMessageId($id);
            $message->getOriginalMessage()->getHeaders()->addTextHeader('X-Resend-Email-ID', $id);
        }
    }

    public function __toString(): string
    {
        return 'resend';
    }

    /**
     * The JSON Resend expects.
     *
     * @return array<string, mixed>
     */
    private function payload(Email $email, Envelope $envelope): array
    {
        $headers = [];
        foreach ($email->getHeaders()->all() as $name => $header) {
            if (! in_array(strtolower($name), self::OWN_HEADERS, true)) {
                $headers[$header->getName()] = $header->getBodyAsString();
            }
        }

        $attachments = [];
        foreach ($email->getAttachments() as $attachment) {
            $item = [
                'filename' => $attachment->getFilename() ?? 'attachment',
                'content' => base64_encode($attachment->getBody()),
                'content_type' => $attachment->getContentType(),
            ];
            if ($attachment->getDisposition() === 'inline' && $attachment->hasContentId()) {
                $item['content_id'] = $attachment->getContentId();
            }
            $attachments[] = $item;
        }

        $copied = array_merge($email->getCc(), $email->getBcc());
        $to = array_values(array_filter($envelope->getRecipients(), fn (Address $address) => ! in_array($address, $copied, false)));

        return array_filter([
            'from' => ($email->getFrom()[0] ?? $envelope->getSender())->toString(),
            'to' => $this->addresses($to),
            'cc' => $this->addresses($email->getCc()),
            'bcc' => $this->addresses($email->getBcc()),
            'reply_to' => $this->addresses($email->getReplyTo()),
            'subject' => (string) $email->getSubject(),
            'html' => $this->body($email->getHtmlBody()),
            'text' => $this->body($email->getTextBody()),
            'headers' => $headers,
            'attachments' => $attachments,
        ], fn (mixed $value) => $value !== null && $value !== [] && $value !== '');
    }

    /**
     * @param  list<Address>  $addresses
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        return array_map(fn (Address $address) => $address->toString(), $addresses);
    }

    /** @param  resource|string|null  $body */
    private function body(mixed $body): ?string
    {
        if (is_resource($body)) {
            return (string) stream_get_contents($body);
        }

        return $body === null ? null : (string) $body;
    }
}
