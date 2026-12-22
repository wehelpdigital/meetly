<?php

namespace Tests\Feature\Mail;

use App\Mail\MeetCustomMail;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetEmails;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * The "resend" mailer sends through Resend's HTTP API with our own transport
 * (no Resend package): the key as a Bearer token, from / to / cc / bcc /
 * reply-to, subject, HTML and text, attachments as base64 with their names;
 * Resend's refusal is a mail error; no key, no request.
 */
class ResendTransportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mail.default' => 'resend',
            'mail.from' => ['address' => 'hello@meetly.ph', 'name' => 'Meetly'],
            'services.resend.key' => 're_test_123',
        ]);
    }

    private function mailable(): Mailable
    {
        return new class extends Mailable
        {
            public function envelope(): Envelope
            {
                return new Envelope(subject: 'Your slides', replyTo: ['coach@example.com']);
            }

            public function content(): Content
            {
                return new Content(htmlString: '<p>Hi <strong>Ana</strong>, here are the slides.</p>');
            }

            /** @return list<Attachment> */
            public function attachments(): array
            {
                return [Attachment::fromData(fn () => "Agenda\n1. Hello", 'agenda.txt')->withMime('text/plain')];
            }
        };
    }

    public function test_it_sends_through_resends_api(): void
    {
        Http::fake(['api.resend.com/*' => Http::response(['id' => 'email_abc123'], 200)]);

        Mail::to('ana@example.com', 'Ana Santos')->cc('team@example.com')->bcc('archive@example.com')->send($this->mailable());

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $this->assertSame('https://api.resend.com/emails', $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertSame('Bearer re_test_123', $request->header('Authorization')[0]);
            $this->assertSame('"Meetly" <hello@meetly.ph>', $request['from']);
            $this->assertSame(['"Ana Santos" <ana@example.com>'], $request['to']);
            $this->assertSame(['team@example.com'], $request['cc']);
            $this->assertSame(['archive@example.com'], $request['bcc']);
            $this->assertSame(['coach@example.com'], $request['reply_to']);
            $this->assertSame('Your slides', $request['subject']);
            $this->assertStringContainsString('<strong>Ana</strong>', $request['html']);
            $this->assertSame([['filename' => 'agenda.txt', 'content' => base64_encode("Agenda\n1. Hello"), 'content_type' => 'text/plain']], $request['attachments']);

            return true;
        });
    }

    public function test_a_meeting_e_mail_goes_with_its_html_and_text(): void
    {
        Http::fake(['api.resend.com/*' => Http::response(['id' => 'email_def456'], 200)]);
        MeetRooms::flush();
        $owner = User::factory()->create();
        $room = MeetRoom::create(['usersId' => $owner->id, 'code' => MeetRoom::newCode(), 'title' => 'Sales webinar', 'mode' => 'webinar', 'engine' => 'p2p', 'status' => 'idle', 'delete_status' => 'active']);
        $rendered = MeetEmails::render($room, ['subject' => 'Thanks, {first_name}', 'body' => "Hi {first_name}\n\n[Our site](https://example.com)"], ['first_name' => 'Ana']);

        Mail::to('ana@example.com')->send(new MeetCustomMail($room, 'thanks', $rendered));

        Http::assertSent(fn (Request $request) => $request['subject'] === 'Thanks, Ana'
            && str_contains($request['html'], 'href="https://example.com"')
            && str_contains($request['text'], 'Hi Ana')
            && str_contains($request['text'], 'Our site (https://example.com)')
            && ! str_contains($request['text'], '<'));
    }

    public function test_a_refusal_is_a_mail_error(): void
    {
        Http::fake(['api.resend.com/*' => Http::response(['statusCode' => 403, 'message' => 'The meetly.ph domain is not verified.'], 403)]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The meetly.ph domain is not verified.');

        Mail::to('ana@example.com')->send($this->mailable());
    }

    public function test_no_key_no_request(): void
    {
        config(['services.resend.key' => null]);
        Mail::purge('resend');
        Http::fake();

        try {
            Mail::to('ana@example.com')->send($this->mailable());
            $this->fail('Sending without a key should fail.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('RESEND_API_KEY', $e->getMessage());
        }
        Http::assertNothingSent();
    }
}
