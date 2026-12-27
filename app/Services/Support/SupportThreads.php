<?php

namespace App\Services\Support;

use App\Mail\SupportReplyMail;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Mother\MotherClient;
use Illuminate\Support\Facades\Mail;

/**
 * Support threads on Meetly's side. DS AXIS keeps the real thread; Meetly
 * keeps a copy for the customer's Help page:
 *
 *   applyStaffMessage()   DS AXIS event ticket.message: store the staff reply (once) and e-mail the customer
 *   applyStatus()         DS AXIS event ticket.status: open / answered / closed
 *   customerReply()       the customer answers on the Help page → POST /support/{number}/messages
 *   sendQueued()          replies that waited while DS AXIS was away (meetly:sync)
 */
class SupportThreads
{
    public const EVENTS = ['ticket.message', 'ticket.status'];

    public function __construct(private MotherClient $mother) {}

    /** @param  array<string, mixed>  $data */
    public function apply(string $type, array $data): void
    {
        match ($type) {
            'ticket.message' => $this->applyStaffMessage($data),
            'ticket.status' => $this->applyStatus($data),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $data  {ref, ticketId, number, subject, name, email, category, status, message: {id, author, name, body, createdAt}} */
    public function applyStaffMessage(array $data): ?SupportMessage
    {
        $message = (array) ($data['message'] ?? []);
        $axisId = (int) ($message['id'] ?? 0);
        $body = trim((string) ($message['body'] ?? ''));
        if ($axisId <= 0 || $body === '' || ($message['author'] ?? 'staff') !== 'staff') {
            return null;
        }
        if (SupportMessage::query()->where('axis_id', $axisId)->exists()) {
            return null;
        }

        $ticket = $this->localTicket($data);
        $reply = $ticket->messages()->create([
            'author' => 'staff',
            'name' => mb_substr(trim((string) ($message['name'] ?? '')) ?: 'LemonJuice support', 0, 150),
            'body' => mb_substr($body, 0, 10000),
            'axis_id' => $axisId,
            'status' => 'sent',
        ]);
        $ticket->forceFill([
            'status' => in_array($data['status'] ?? null, ['open', 'answered', 'closed'], true) ? $data['status'] : 'answered',
            'replied_at' => now(),
        ])->save();

        $to = $ticket->user && ! str_ends_with((string) $ticket->user->email, '@meetly.invalid') ? $ticket->user->email : $ticket->email;
        if (! str_ends_with((string) $to, '@meetly.invalid')) {
            Mail::to($to)->queue(new SupportReplyMail($ticket, $reply));
        }

        return $reply;
    }

    /** @param  array<string, mixed>  $data  {ticketId, number, status} */
    public function applyStatus(array $data): void
    {
        $status = (string) ($data['status'] ?? '');
        if (! in_array($status, ['open', 'answered', 'closed'], true)) {
            return;
        }
        $ticket = $this->findTicket($data);
        $ticket?->forceFill(['status' => $status])->save();
    }

    /** The customer's reply: kept here at once, then sent to DS AXIS (queued when it can't be reached). */
    public function customerReply(SupportTicket $ticket, string $body): SupportMessage
    {
        $message = $ticket->messages()->create([
            'author' => 'customer',
            'name' => $ticket->user?->name ?? $ticket->name,
            'body' => $body,
            'status' => 'queued',
        ]);
        $ticket->forceFill(['status' => $ticket->number ? 'open' : $ticket->status])->save();
        $this->forward($message);

        return $message->fresh();
    }

    /** Sends replies that are still queued (their ticket must have reached DS AXIS first). */
    public function sendQueued(): int
    {
        $sent = 0;
        SupportMessage::query()->with('ticket.user')->where('status', 'queued')->where('author', 'customer')
            ->where('created_at', '>', now()->subDays(7))->orderBy('id')->limit(50)->get()
            ->each(function (SupportMessage $message) use (&$sent) {
                if ($this->forward($message)) {
                    $sent++;
                }
            });

        return $sent;
    }

    private function forward(SupportMessage $message): bool
    {
        $ticket = $message->ticket;
        if (! $ticket?->number) {
            return false;
        }

        $answer = $this->mother->supportMessage($ticket->number, [
            'ref' => $ticket->user?->axisRef(),
            'name' => $message->name ?? $ticket->name,
            'email' => $ticket->user?->email ?? $ticket->email,
            'body' => $message->body,
        ]);
        if (! $answer['ok']) {
            return false;
        }

        $message->forceFill(['status' => 'sent', 'axis_id' => $answer['data']['id'] ?? null])->save();
        if (! empty($answer['data']['ticketId']) && ! $ticket->axis_id) {
            $ticket->forceFill(['axis_id' => (int) $answer['data']['ticketId']])->save();
        }

        return true;
    }

    /** @param  array<string, mixed>  $data */
    private function findTicket(array $data): ?SupportTicket
    {
        $axisId = (int) ($data['ticketId'] ?? 0);
        $number = (string) ($data['number'] ?? '');

        return ($axisId > 0 ? SupportTicket::query()->where('axis_id', $axisId)->first() : null)
            ?? ($number !== '' ? SupportTicket::query()->where('number', $number)->first() : null);
    }

    /**
     * The local copy of the ticket an event is about; made from the event when Meetly never had it
     * (a ticket whose answer from DS AXIS got lost).
     *
     * @param  array<string, mixed>  $data
     */
    private function localTicket(array $data): SupportTicket
    {
        $ticket = $this->findTicket($data);
        if (! $ticket) {
            $user = User::findByAxisRef((string) ($data['ref'] ?? ''));
            $ticket = SupportTicket::create([
                'user_id' => $user?->id,
                'name' => mb_substr((string) ($data['name'] ?? $user?->name ?? 'Customer'), 0, 120),
                'email' => mb_substr((string) ($data['email'] ?? $user?->email ?? ''), 0, 190),
                'category' => array_key_exists((string) ($data['category'] ?? ''), SupportTicket::CATEGORIES) ? $data['category'] : 'other',
                'subject' => mb_substr((string) ($data['subject'] ?? 'Support'), 0, 160),
                'message' => (string) ($data['firstMessage'] ?? ''),
                'number' => $data['number'] ?? null,
                'status' => 'sent',
            ]);
        }

        $fill = array_filter([
            'axis_id' => $ticket->axis_id ? null : ((int) ($data['ticketId'] ?? 0) ?: null),
            'number' => $ticket->number ? null : ($data['number'] ?? null),
        ]);
        if ($fill) {
            $ticket->forceFill($fill)->save();
        }

        return $ticket;
    }
}
