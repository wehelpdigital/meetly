<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\User;
use App\Services\Admin\AdminActor;
use App\Services\Admin\AdminAudit;
use App\Services\Mother\MotherAdmin;
use App\Support\LiveList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Admin > Orders: DS AXIS's checkouts (DS AXIS is the source of truth), with
 * the GCash receipt (proxied through Meetly), the AI's reading, and approve /
 * reject / read again. Approving in DS AXIS sends payment.updated back to
 * Meetly as always, which starts the plan or adds what was bought. The list
 * (25 a page, as DS AXIS cuts it) follows its search, tabs and filters in
 * place (LiveList, fragment "orders").
 */
class OrdersController extends Controller
{
    public const STATUSES = [
        'review' => 'Needs a person',
        'pending' => 'Waiting for payment',
        'paid' => 'Paid',
        'rejected' => 'Rejected',
        'cancelled' => 'Cancelled',
        'expired' => 'Expired',
        'refunded' => 'Refunded',
    ];

    public function __construct(private MotherAdmin $mother, private AdminAudit $audit) {}

    public function index(Request $request): View|Response
    {
        $filters = [
            'status' => array_key_exists((string) $request->query('status'), self::STATUSES) ? (string) $request->query('status') : '',
            'method' => array_key_exists((string) $request->query('method'), Payment::METHODS) ? (string) $request->query('method') : '',
            'q' => LiveList::search($request),
            'from' => $this->date($request->query('from')),
            'to' => $this->date($request->query('to')),
            'page' => max(1, (int) $request->query('page', 1)),
        ];
        $answer = $this->mother->payments($filters);
        $result = $answer['ok'] ? (array) $answer['data'] : null;

        return LiveList::respond($request, view('admin.orders.index', [
            'filters' => $filters,
            'orders' => $result === null ? null : LiveList::counted((array) ($result['items'] ?? []), (int) ($result['total'] ?? 0),
                MotherAdmin::PER_PAGE, (int) ($result['page'] ?? 1), $request),
            'counts' => (array) ($result['counts'] ?? []),
            'axisMessage' => $answer['ok'] ? null : $answer['message'],
            'statuses' => self::STATUSES,
        ]), 'orders');
    }

    public function show(string $token): View
    {
        $answer = $this->mother->payment($token);
        abort_if($answer['status'] === 404, 404);
        $payment = $answer['ok'] ? (array) ($answer['data']['payment'] ?? []) : null;

        return view('admin.orders.show', [
            'token' => $token,
            'payment' => $payment,
            'events' => $answer['ok'] ? (array) ($answer['data']['events'] ?? []) : [],
            'customer' => $payment ? User::findByAxisRef((string) ($payment['ref'] ?? '')) : null,
            'axisMessage' => $answer['ok'] ? null : $answer['message'],
            'statuses' => self::STATUSES,
            // Meetly's copy of it is paid: the receipt the customer sees (/billing/receipts/{token})
            'hasReceipt' => Payment::query()->where('token', $token)->where('status', 'paid')->exists(),
        ]);
    }

    /** The buyer's GCash receipt, fetched from DS AXIS for admins (never cached, never public). */
    public function receipt(string $token): Response
    {
        $proof = $this->mother->proof($token);
        abort_unless($proof['ok'], 404);

        return response($proof['body'], 200, [
            'Content-Type' => $proof['type'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="receipt-'.substr($token, 0, 8).'"',
        ]);
    }

    public function approve(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
            'admin_note' => ['nullable', 'string', 'max:5000'],
        ]);
        $by = AdminActor::fromRequest($request);

        return $this->after($this->mother->approve($token, $data['note'] ?? null, $data['admin_note'] ?? null, $by), $by, 'order.approved', $token,
            'Approved. What the customer bought starts in a moment.');
    }

    public function reject(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate([
            'note' => ['required', 'string', 'max:1000'],
            'admin_note' => ['nullable', 'string', 'max:5000'],
        ], ['note.required' => 'Say why, in words the customer will read.']);
        $by = AdminActor::fromRequest($request);

        return $this->after($this->mother->reject($token, $data['note'], $data['admin_note'] ?? null, $by), $by, 'order.rejected', $token,
            'Rejected. The customer sees your note in LemonJuice.', ['note' => $data['note']]);
    }

    public function recheck(Request $request, string $token): RedirectResponse
    {
        $by = AdminActor::fromRequest($request);

        return $this->after($this->mother->recheck($token, $by), $by, 'order.rechecked', $token, 'The receipt was read again.');
    }

    /** @param  array<string, mixed>  $details */
    private function after(array $answer, AdminActor $by, string $action, string $token, string $success, array $details = []): RedirectResponse
    {
        $back = redirect()->route('admin.orders.show', $token);
        if (! $answer['ok']) {
            return $back->with('error', $answer['message'] ?: 'DS AXIS did not take that.');
        }

        $payment = (array) ($answer['data'] ?? []);
        $this->audit->record($by, $action, User::findByAxisRef((string) ($payment['ref'] ?? '')), $details + [
            'token' => $token,
            'title' => $payment['title'] ?? null,
            'amount' => $payment['amount'] ?? null,
            'status' => $payment['status'] ?? null,
        ]);

        return $back->with('success', $success);
    }

    private function date(mixed $value): string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : '';
    }
}
