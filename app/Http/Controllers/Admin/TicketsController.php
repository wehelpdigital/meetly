<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Admin\AdminActor;
use App\Services\Admin\AdminAudit;
use App\Services\Mother\MotherAdmin;
use App\Support\LiveList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin > Support tickets. DS AXIS keeps the threads: this lists and shows
 * them, posts staff replies (DS AXIS sends each one back as ticket.message,
 * so the customer gets the e-mail and sees it in the app) and keeps status
 * and internal notes (staff only, stored in DS AXIS). The list (25 a page,
 * as DS AXIS cuts it) follows its search, tabs and filter in place (LiveList,
 * fragment "tickets").
 */
class TicketsController extends Controller
{
    public const STATUSES = ['open' => 'Open', 'answered' => 'Answered', 'closed' => 'Closed'];

    public function __construct(private MotherAdmin $mother, private AdminAudit $audit) {}

    public function index(Request $request): View|Response
    {
        $filters = [
            'status' => array_key_exists((string) $request->query('status'), self::STATUSES) || $request->query('status') === 'all' ? (string) $request->query('status') : 'open',
            'category' => array_key_exists((string) $request->query('category'), SupportTicket::CATEGORIES) ? (string) $request->query('category') : '',
            'q' => LiveList::search($request),
            'page' => max(1, (int) $request->query('page', 1)),
        ];
        $answer = $this->mother->tickets(['status' => $filters['status'] === 'all' ? '' : $filters['status']] + $filters);
        $result = $answer['ok'] ? (array) $answer['data'] : null;

        return LiveList::respond($request, view('admin.tickets.index', [
            'filters' => $filters,
            'tickets' => $result === null ? null : LiveList::counted((array) ($result['items'] ?? []), (int) ($result['total'] ?? 0),
                MotherAdmin::PER_PAGE, (int) ($result['page'] ?? 1), $request),
            'counts' => (array) ($result['counts'] ?? []),
            'axisMessage' => $answer['ok'] ? null : $answer['message'],
            'statuses' => self::STATUSES,
            'categories' => SupportTicket::CATEGORIES,
        ]), 'tickets');
    }

    public function show(int $ticket): View
    {
        $answer = $this->mother->ticket($ticket);
        abort_if($answer['status'] === 404, 404);
        $data = $answer['ok'] ? $answer['data'] : null;

        return view('admin.tickets.show', [
            'id' => $ticket,
            'ticket' => $data ? (array) ($data['ticket'] ?? []) : null,
            'messages' => $data ? (array) ($data['messages'] ?? []) : [],
            'customer' => $data ? User::findByAxisRef((string) ($data['ticket']['ref'] ?? '')) : null,
            'axisMessage' => $answer['ok'] ? null : $answer['message'],
            'statuses' => self::STATUSES,
            'categories' => SupportTicket::CATEGORIES,
        ]);
    }

    public function reply(Request $request, int $ticket): RedirectResponse
    {
        $data = $request->validateWithBag('reply', ['body' => ['required', 'string', 'min:2', 'max:10000']]);
        $by = AdminActor::fromRequest($request);
        $answer = $this->mother->replyToTicket($ticket, $data['body'], $by);

        return $this->after($answer, $by, 'ticket.replied', $ticket, 'Reply sent. The customer gets it by e-mail and in the app.');
    }

    public function status(Request $request, int $ticket): RedirectResponse
    {
        $data = $request->validateWithBag('status', [
            'status' => ['required', Rule::in(array_keys(self::STATUSES))],
            'internal_notes' => ['nullable', 'string', 'max:20000'],
        ]);
        $by = AdminActor::fromRequest($request);
        $answer = $this->mother->updateTicket($ticket, $data['status'], $data['internal_notes'] ?? null, $by);

        return $this->after($answer, $by, 'ticket.updated', $ticket, 'Ticket saved.', ['status' => $data['status']]);
    }

    /** @param  array<string, mixed>  $details */
    private function after(array $answer, AdminActor $by, string $action, int $ticket, string $success, array $details = []): RedirectResponse
    {
        $back = redirect()->route('admin.tickets.show', $ticket);
        if (! $answer['ok']) {
            return $back->withInput()->with('error', $answer['message'] ?: 'DS AXIS did not take that.');
        }

        $saved = (array) ($answer['data'] ?? []);
        $this->audit->record($by, $action, User::findByAxisRef((string) ($saved['ref'] ?? '')), $details + [
            'ticket' => $saved['number'] ?? $ticket,
        ]);

        return $back->with('success', $success);
    }
}
