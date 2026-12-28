<?php

namespace App\Services\Mother;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/**
 * DS AXIS's /api/meetly/v1 (the mother app): plans, the client registry,
 * checkouts (GCash receipt checked by DS AXIS's AI, or PayPal) and support.
 * Every call is signed (MotherSignature). Answers come back as
 * ['ok' => bool, 'status' => int, 'data' => array|null, 'message' => string].
 * Meetly never decides anything about money: it shows what DS AXIS says and
 * passes on what the buyer sends.
 */
class MotherClient
{
    private const PREFIX = '/api/meetly/v1';

    public function configured(): bool
    {
        return trim((string) config('meetly.mother.token')) !== '' && (string) config('meetly.mother.url') !== '';
    }

    /** Plans, webinar time, storage packs, GCash/PayPal availability; null when DS AXIS can't be reached. */
    public function site(): ?array
    {
        $answer = $this->get('/site');

        return $answer['ok'] ? $answer['data'] : null;
    }

    public function syncClient(User $user, array $stats = []): array
    {
        return $this->post('/clients', [
            'ref' => $user->axisRef(),
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'plan' => $user->planKey(),
            'planEndsAt' => $user->planEndsAt()?->toIso8601String(),
            'registeredAt' => $user->created_at?->toIso8601String(),
            'lastSeenAt' => $user->last_seen_at?->toIso8601String(),
            'stats' => (object) $stats,
        ]);
    }

    /**
     * Opens a checkout in DS AXIS, which prices it: a plan ({type: plan, plan, months}), webinar time
     * ({type: hours, packs}) or a storage pack ({type: storage, pack: "20gb"}).
     *
     * @param  array{type: string, plan?: string, months?: int, packs?: int, pack?: string}  $item
     */
    public function createCheckout(User $user, array $item, ?string $ip): array
    {
        return $this->post('/checkouts', [
            'ref' => $user->axisRef(),
            'name' => $user->name,
            'email' => $user->email,
            'item' => $item,
            'ip' => $ip,
        ]);
    }

    public function checkout(string $token): array
    {
        return $this->get('/checkouts/'.rawurlencode($token));
    }

    /**
     * A transfer's receipt screenshot: GCash (with the number it was sent from) or a
     * bank transfer, into the account the buyer picked (accountId, one of the
     * checkout's "accounts"; null: the main one).
     */
    public function uploadGcash(string $token, UploadedFile $proof, string $reference, ?string $senderNumber, ?string $senderName, ?string $ip, string $method = 'gcash', ?int $accountId = null): array
    {
        $path = self::PREFIX.'/checkouts/'.rawurlencode($token).'/gcash';
        $payload = json_encode(array_filter([
            'method' => $method,
            'accountId' => $accountId,
            'reference' => $reference,
            'senderNumber' => $senderNumber,
            'senderName' => $senderName,
            'ip' => $ip,
        ], fn ($v) => $v !== null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->send(fn () => Http::withHeaders(MotherSignature::headers($this->secret(), 'POST', $path, $payload))
            ->connectTimeout(8)
            ->timeout(90)
            ->attach('proof', (string) file_get_contents($proof->getRealPath()), $proof->getClientOriginalName() ?: 'receipt.png', ['Content-Type' => $proof->getMimeType()])
            ->post($this->base().$path, ['payload' => $payload]));
    }

    public function startPaypal(string $token, string $returnUrl, string $cancelUrl, ?string $ip): array
    {
        return $this->post('/checkouts/'.rawurlencode($token).'/paypal', [
            'returnUrl' => $returnUrl,
            'cancelUrl' => $cancelUrl,
            'ip' => $ip,
        ], ['approveUrl']);
    }

    public function capturePaypal(string $token, string $orderId): array
    {
        return $this->post('/checkouts/'.rawurlencode($token).'/paypal/capture', ['orderId' => $orderId], [], 90);
    }

    public function cancelCheckout(string $token): array
    {
        return $this->post('/checkouts/'.rawurlencode($token).'/cancel', []);
    }

    /** What AI clips spent this cycle of the Claude credits (AiRouter::report), for DS AXIS's Settings. */
    public function aiUsage(array $report): array
    {
        return $this->post('/ai-usage', $report);
    }

    public function payments(User $user): array
    {
        return $this->get('/clients/'.rawurlencode($user->axisRef()).'/payments');
    }

    public function support(array $ticket): array
    {
        return $this->post('/support', $ticket);
    }

    /**
     * The customer's reply in a support thread (DS AXIS reopens the ticket) → {id, ticketId, status}.
     *
     * @param  array{ref: ?string, body: string, name?: string, email?: string}  $message
     */
    public function supportMessage(string $number, array $message): array
    {
        return $this->post('/support/'.rawurlencode($number).'/messages', $message);
    }

    private function get(string $path, array $query = []): array
    {
        $full = self::PREFIX.$path;

        return $this->send(fn () => Http::withHeaders(MotherSignature::headers($this->secret(), 'GET', $full, null, $query))
            ->connectTimeout(8)
            ->timeout((int) config('meetly.mother.timeout', 20))
            ->get($this->base().$full.($query ? '?'.MotherSignature::query($query) : '')));
    }

    /** @param  string[]  $extra  answer fields kept beside data (approveUrl, say) */
    private function post(string $path, array $body, array $extra = [], ?int $timeout = null): array
    {
        $full = self::PREFIX.$path;
        $json = json_encode((object) $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->send(fn () => Http::withHeaders(MotherSignature::headers($this->secret(), 'POST', $full, $json))
            ->connectTimeout(8)
            ->timeout($timeout ?? (int) config('meetly.mother.timeout', 20))
            ->withBody($json, 'application/json')
            ->post($this->base().$full), $extra);
    }

    /** @param  callable(): Response  $send */
    private function send(callable $send, array $extra = []): array
    {
        if (! $this->configured()) {
            return ['ok' => false, 'status' => 503, 'data' => null, 'message' => 'Payments are not open just now. Please try again later.'];
        }

        try {
            $response = $send();
        } catch (ConnectionException $e) {
            report($e);

            return ['ok' => false, 'status' => 503, 'data' => null, 'message' => 'We could not reach our payment desk just now. Please try again in a moment.'];
        }

        $data = $response->json('data');
        $answer = [
            'ok' => $response->successful() && is_array($data),
            'status' => $response->status(),
            'data' => is_array($data) ? $data : null,
            'message' => (string) ($response->json('message') ?: ($response->successful() ? '' : 'Something went wrong. Please try again.')),
        ];
        foreach ($extra as $key) {
            $answer[$key] = $response->json($key);
        }

        return $answer;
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
