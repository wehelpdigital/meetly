<?php

namespace App\Services\Mother;

use App\Services\Admin\AdminActor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * DS AXIS's admin endpoints for Meetly's /admin (signed like every call,
 * /api/meetly/v1/admin/...). DS AXIS stays the source of truth for payments
 * and tickets; Meetly's admin pages read and act through these. Every write
 * says who did it (`by: {name, email}`).
 *
 *   GET  /admin/overview                     counts for the dashboard
 *   GET  /admin/payments                     ?status&method&q&from&to&page  (PER_PAGE a page: items, page, total, counts)
 *   GET  /admin/payments/{token}             one checkout, its receipt reading and events
 *   GET  /admin/payments/{token}/proof       the GCash receipt image
 *   POST /admin/payments/{token}/approve     {note?, adminNote?, by}
 *   POST /admin/payments/{token}/reject      {note, adminNote?, by}
 *   POST /admin/payments/{token}/recheck     {by}
 *   GET  /admin/tickets                      ?status&category&q&page        (the same)
 *   GET  /admin/tickets/{id}                 the thread and internal notes
 *   POST /admin/tickets/{id}/reply           {body, by}  (DS AXIS sends ticket.message back)
 *   POST /admin/tickets/{id}/status          {status, internalNotes?, by}
 *   GET  /admin/sales                        ?from&to&group=day|month
 *   POST /admin/clients/{ref}/status         {status, reason, by}
 *   GET  /admin/studio                       ?email  the video editor's "Schedule in DS AXIS": whose Studio, accounts, platforms
 *   POST /admin/studio/uploads               {email, name, mime, size, coverMs?, by} → {uploadKey, chunkSize, media}
 *   POST /admin/studio/uploads/chunk         ?key&index, the raw bytes (+ X-Meetly-Part)
 *   POST /admin/studio/uploads/finish        {key, width?, height?, duration?, thumb?}
 *   POST /admin/studio/uploads/abort         {key}
 *   POST /admin/studio/posts                 {email, mediaId, title?, caption?, when, scheduledAt?, targets, by}
 *
 * Answers: ['ok' => bool, 'status' => int, 'data' => array|null, 'message' => string].
 */
class MotherAdmin
{
    private const PREFIX = '/api/meetly/v1/admin';

    /** How many a page DS AXIS's lists answer (MeetlyAdminApiController::PER_PAGE there). */
    public const PER_PAGE = 25;

    public function __construct(private MotherClient $mother) {}

    public function configured(): bool
    {
        return $this->mother->configured();
    }

    public function overview(): array
    {
        return $this->get('/overview');
    }

    /** @param  array<string, mixed>  $filters */
    public function payments(array $filters = []): array
    {
        return $this->get('/payments', $filters);
    }

    public function payment(string $token): array
    {
        return $this->get('/payments/'.rawurlencode($token));
    }

    /**
     * The receipt picture: ['ok' => bool, 'status' => int, 'body' => string, 'type' => string].
     *
     * @return array{ok: bool, status: int, body: string, type: string}
     */
    public function proof(string $token): array
    {
        $path = self::PREFIX.'/payments/'.rawurlencode($token).'/proof';
        if (! $this->configured()) {
            return ['ok' => false, 'status' => 503, 'body' => '', 'type' => ''];
        }

        try {
            $response = Http::withHeaders(MotherSignature::headers($this->secret(), 'GET', $path, null))
                ->connectTimeout(8)
                ->timeout(30)
                ->get($this->base().$path);
        } catch (ConnectionException $e) {
            report($e);

            return ['ok' => false, 'status' => 503, 'body' => '', 'type' => ''];
        }

        $type = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));

        return [
            'ok' => $response->successful() && in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true),
            'status' => $response->status(),
            'body' => $response->body(),
            'type' => $type,
        ];
    }

    public function approve(string $token, ?string $note, ?string $adminNote, AdminActor $by): array
    {
        return $this->post('/payments/'.rawurlencode($token).'/approve', ['note' => $note, 'adminNote' => $adminNote, 'by' => $by->by()]);
    }

    public function reject(string $token, string $note, ?string $adminNote, AdminActor $by): array
    {
        return $this->post('/payments/'.rawurlencode($token).'/reject', ['note' => $note, 'adminNote' => $adminNote, 'by' => $by->by()]);
    }

    public function recheck(string $token, AdminActor $by): array
    {
        return $this->post('/payments/'.rawurlencode($token).'/recheck', ['by' => $by->by()], 120);
    }

    /** @param  array<string, mixed>  $filters */
    public function tickets(array $filters = []): array
    {
        return $this->get('/tickets', $filters);
    }

    public function ticket(int $id): array
    {
        return $this->get('/tickets/'.$id);
    }

    public function replyToTicket(int $id, string $body, AdminActor $by): array
    {
        return $this->post('/tickets/'.$id.'/reply', ['body' => $body, 'by' => $by->by()]);
    }

    public function updateTicket(int $id, string $status, ?string $internalNotes, AdminActor $by): array
    {
        return $this->post('/tickets/'.$id.'/status', ['status' => $status, 'internalNotes' => $internalNotes, 'by' => $by->by()]);
    }

    public function sales(string $from, string $to, string $group): array
    {
        return $this->get('/sales', ['from' => $from, 'to' => $to, 'group' => $group]);
    }

    public function clientStatus(string $ref, string $status, string $reason, AdminActor $by): array
    {
        return $this->post('/clients/'.rawurlencode($ref).'/status', ['status' => $status, 'reason' => $reason, 'by' => $by->by()]);
    }

    /** Whose Studio the video goes into (the DS AXIS user with this e-mail address, else its owner), its companies' accounts, the platforms. */
    public function studio(string $email): array
    {
        return $this->get('/studio', ['email' => $email]);
    }

    /**
     * A finished video into Studio: started, sent in DS AXIS's chunks, finished.
     *
     * @param  array{email: string, name: string, mime: string, size: int, coverMs?: ?int}  $video
     */
    public function studioStart(array $video, AdminActor $by): array
    {
        return $this->post('/studio/uploads', $video + ['by' => $by->by()]);
    }

    /** One chunk, as the raw body (signed as the body); its key and number bound to the call by X-Meetly-Part. */
    public function studioChunk(string $key, int $index, string $bytes): array
    {
        $full = self::PREFIX.'/studio/uploads/chunk';
        $timestamp = time();
        $part = hash_hmac('sha256', $timestamp.'.'.$key.'.'.$index, $this->secret());

        return $this->send(fn () => Http::withHeaders(MotherSignature::headers($this->secret(), 'POST', $full, $bytes, [], $timestamp) + ['X-Meetly-Part' => $part])
            ->connectTimeout(8)
            ->timeout(60)
            ->withBody($bytes, 'application/octet-stream')
            ->post($this->base().$full.'?'.http_build_query(['key' => $key, 'index' => $index])));
    }

    /** @param  array{key: string, width?: int, height?: int, duration?: float, thumb?: ?string}  $fields */
    public function studioFinish(array $fields): array
    {
        return $this->post('/studio/uploads/finish', $fields, 60);
    }

    public function studioAbort(string $key): array
    {
        return $this->post('/studio/uploads/abort', ['key' => $key]);
    }

    /**
     * The video scheduled with the Scheduler's own save there: its checks, times and words.
     *
     * @param  array{email: string, mediaId: int, title?: string, caption?: string, when: string, scheduledAt?: ?string, targets: array<int, array<string, mixed>>}  $post
     */
    public function studioSchedule(array $post, AdminActor $by): array
    {
        return $this->post('/studio/posts', $post + ['by' => $by->by()], 60);
    }

    /** @param  array<string, mixed>  $query */
    private function get(string $path, array $query = []): array
    {
        $full = self::PREFIX.$path;
        $query = array_map('strval', array_filter($query, fn ($value) => $value !== null && $value !== ''));

        return $this->send(fn () => Http::withHeaders(MotherSignature::headers($this->secret(), 'GET', $full, null, $query))
            ->connectTimeout(8)
            ->timeout((int) config('meetly.mother.timeout', 20))
            ->get($this->base().$full.($query ? '?'.MotherSignature::query($query) : '')));
    }

    /** @param  array<string, mixed>  $body */
    private function post(string $path, array $body, ?int $timeout = null): array
    {
        $full = self::PREFIX.$path;
        $json = json_encode((object) $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->send(fn () => Http::withHeaders(MotherSignature::headers($this->secret(), 'POST', $full, $json))
            ->connectTimeout(8)
            ->timeout($timeout ?? (int) config('meetly.mother.timeout', 20))
            ->withBody($json, 'application/json')
            ->post($this->base().$full));
    }

    /** @param  callable(): Response  $send */
    private function send(callable $send): array
    {
        if (! $this->configured()) {
            return ['ok' => false, 'status' => 503, 'data' => null, 'message' => 'LemonJuice is not linked to DS AXIS (MOTHER_API_TOKEN), so this is not available.'];
        }

        try {
            $response = $send();
        } catch (ConnectionException $e) {
            report($e);

            return ['ok' => false, 'status' => 503, 'data' => null, 'message' => 'DS AXIS could not be reached just now. Please try again in a moment.'];
        }

        $data = $response->json('data');

        return [
            'ok' => $response->successful() && is_array($data),
            'status' => $response->status(),
            'data' => is_array($data) ? $data : null,
            'message' => (string) ($response->json('message') ?: ($response->successful() ? '' : 'DS AXIS answered '.$response->status().'.')),
        ];
    }

    private function base(): string
    {
        return (string) config('meetly.mother.url');
    }

    private function secret(): string
    {
        return trim((string) config('meetly.mother.token'));
    }
}
