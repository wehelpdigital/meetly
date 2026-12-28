<?php

namespace Tests\Concerns;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/**
 * DS AXIS's admin endpoints (/api/meetly/v1/admin/...) as Meetly's /admin
 * reads them, with fixtures in the shapes DS AXIS answers. Use with
 * InteractsWithAxis (linkAxis()).
 */
trait FakesAxisAdmin
{
    protected string $orderToken = 'Tok0123456789abcdefghijABCDEFGHIJ01234567';

    /** What DS AXIS answers to POST /admin/clients/{ref}/status. */
    protected int $axisClientStatusCode = 200;

    /** Changes to the checkout GET /admin/payments/{token} answers (read when it is asked). */
    protected array $orderOverrides = [];

    /**
     * Fakes DS AXIS with every admin endpoint answering; $routes (path under
     * /api/meetly/v1 => response) come first, so a test can override one.
     *
     * @param  array<string, mixed>  $routes
     */
    protected function fakeAxisAdmin(array $routes = []): Factory
    {
        $token = $this->orderToken;

        return $this->fakeAxis($routes + [
            '/admin/overview*' => Http::response(['data' => ['reviews' => 2, 'openTickets' => 3, 'clients' => 10, 'paying' => 4]]),
            '/admin/payments/'.$token.'/proof*' => Http::response('JPEGDATA', 200, ['Content-Type' => 'image/jpeg']),
            '/admin/payments/'.$token.'/approve' => Http::response(['data' => $this->axisOrder(['status' => 'paid'])]),
            '/admin/payments/'.$token.'/reject' => Http::response(['data' => $this->axisOrder(['status' => 'rejected'])]),
            '/admin/payments/'.$token.'/recheck' => Http::response(['data' => $this->axisOrder()]),
            '/admin/payments/'.$token.'*' => fn () => Http::response(['data' => ['payment' => $this->axisOrder($this->orderOverrides), 'events' => [
                ['type' => 'payment.updated', 'status' => 'delivered', 'delivery' => 'Delivered', 'lastError' => null, 'createdAt' => now()->toIso8601String()],
            ]]]),
            '/admin/payments*' => Http::response(['data' => ['items' => [$this->axisOrder()], 'page' => 1, 'pages' => 1, 'total' => 1, 'counts' => ['review' => 1]]]),
            '/admin/tickets/7/reply' => Http::response(['data' => ['ref' => 'u_1', 'number' => 'MTL-000007'] + $this->axisTicket()]),
            '/admin/tickets/7/status' => Http::response(['data' => ['ref' => 'u_1', 'number' => 'MTL-000007'] + $this->axisTicket()]),
            '/admin/tickets/7*' => Http::response(['data' => $this->axisTicket()]),
            '/admin/tickets*' => Http::response(['data' => ['items' => [[
                'id' => 7, 'number' => 'MTL-000007', 'subject' => 'Recording has no sound', 'name' => 'Lia Santos', 'email' => 'lia@example.ph',
                'ref' => 'u_1', 'category' => 'technical', 'status' => 'open', 'replies' => 1, 'lastActivityAt' => now()->toIso8601String(),
                'createdAt' => now()->subDay()->toIso8601String(),
            ]], 'page' => 1, 'pages' => 1, 'total' => 1, 'counts' => ['open' => 1]]]),
            '/admin/sales*' => Http::response(['data' => $this->axisSales()]),
            '/admin/clients/*/status' => fn () => $this->axisClientStatusCode < 300
                ? Http::response(['data' => ['ref' => 'u_1', 'status' => 'suspended']])
                : Http::response(['message' => 'DS AXIS is down'], $this->axisClientStatusCode),
        ]);
    }

    /**
     * A checkout as DS AXIS's admin view describes it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function axisOrder(array $overrides = []): array
    {
        return array_replace([
            'token' => $this->orderToken, 'ref' => 'u_1', 'name' => 'Lia Santos', 'email' => 'lia@example.ph', 'title' => 'Meetly Starter — 1 month',
            'itemType' => 'plan', 'amount' => 200, 'currency' => 'PHP', 'status' => 'review', 'method' => 'gcash', 'reference' => '1023 796 539709',
            'createdAt' => now()->subHour()->toIso8601String(), 'paidAt' => null, 'senderNumber' => '09171234567', 'senderName' => 'Lia S.',
            'paypalPayer' => null, 'note' => null, 'adminNote' => null,
            'aiVerdict' => ['verdict' => 'unsure', 'summary' => 'The name is hard to read.', 'checks' => [
                ['label' => 'Amount matches', 'ok' => true, 'detail' => '₱200.00', 'hard' => true],
                ['label' => 'Recipient name', 'ok' => null, 'detail' => 'Could not read it', 'hard' => false],
            ], 'notes' => null],
            'hasProof' => true, 'reviewedAt' => null, 'reviewedBy' => null, 'callbackStatus' => 'delivered',
            'can' => ['approve' => true, 'reject' => true, 'recheck' => true],
        ], $overrides);
    }

    /** @return array<string, mixed> */
    protected function axisTicket(): array
    {
        return [
            'ticket' => [
                'id' => 7, 'number' => 'MTL-000007', 'subject' => 'Recording has no sound', 'name' => 'Lia Santos', 'email' => 'lia@example.ph',
                'ref' => 'u_1', 'category' => 'technical', 'status' => 'open', 'message' => 'My recording from today is silent.',
                'internalNotes' => 'Check the mic setting.', 'createdAt' => now()->subDay()->toIso8601String(), 'answeredAt' => null, 'closedAt' => null,
                'handledBy' => null,
            ],
            'messages' => [
                ['id' => 1, 'author' => 'staff', 'name' => 'Ana Cruz', 'body' => 'Which browser do you use?', 'via' => 'axis', 'createdAt' => now()->subHours(20)->toIso8601String()],
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected function axisSales(): array
    {
        $today = now('Asia/Manila')->toDateString();

        return [
            'from' => $today, 'to' => $today, 'group' => 'day',
            'totals' => ['paidCount' => 2, 'paidAmount' => 1200, 'averageOrder' => 600, 'rejectedCount' => 1, 'rejectedAmount' => 200, 'refundedCount' => 0, 'refundedAmount' => 0],
            'rows' => [['period' => $today, 'label' => now('Asia/Manila')->format('M j'), 'count' => 2, 'amount' => 1200, 'plans' => 200, 'extras' => 1000, 'gcash' => 200, 'paypal' => 1000]],
            'byItem' => [['key' => 'hours', 'label' => 'Webinar time', 'count' => 1, 'amount' => 1000], ['key' => 'plan:starter', 'label' => 'Starter plan', 'count' => 1, 'amount' => 200]],
            'byMethod' => [['key' => 'paypal', 'label' => 'PayPal', 'count' => 1, 'amount' => 1000], ['key' => 'gcash', 'label' => 'GCash', 'count' => 1, 'amount' => 200]],
            'lines' => [
                ['date' => $today.' 10:00', 'status' => 'paid', 'itemType' => 'hours', 'title' => 'Meetly webinar time — 12 hours', 'ref' => 'u_1', 'name' => '=HYPERLINK("http://x.test")',
                    'email' => 'lia@example.ph', 'method' => 'PayPal', 'reference' => 'CAP1', 'amount' => 1000, 'currency' => 'PHP'],
                ['date' => $today.' 09:00', 'status' => 'paid', 'itemType' => 'plan', 'title' => 'Meetly Starter — 1 month', 'ref' => 'u_2', 'name' => 'Ben Cruz',
                    'email' => 'ben@example.ph', 'method' => 'GCash', 'reference' => '1023 796 539709', 'amount' => 200, 'currency' => 'PHP'],
            ],
        ];
    }
}
