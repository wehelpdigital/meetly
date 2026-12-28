<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Services\Mother\MotherClient;
use App\Services\Support\SupportThreads;
use App\Support\LiveList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Help & support. Messages are kept here and forwarded to the support desk in
 * DS AXIS (POST /support); when DS AXIS can't be reached the ticket stays
 * "queued" and the scheduler sends it later (meetly:sync). Each ticket is a
 * thread: staff replies arrive from DS AXIS (ticket.message) and the customer
 * answers here (SupportThreads).
 */
class SupportController extends Controller
{
    /** Tickets a page. */
    private const PER_PAGE = 8;

    public function __construct(private MotherClient $mother, private SupportThreads $threads) {}

    /**
     * The customer's tickets, newest first, 8 a page, searched by subject, number or what they wrote (in place:
     * LiveList, fragment "tickets"). A link to one ticket (?ticket=, from the reply e-mail) opens the page it is on.
     */
    public function index(Request $request): View|Response
    {
        $search = LiveList::search($request);
        $mine = SupportTicket::query()->where('user_id', $request->user()->id);
        $found = (clone $mine)->tap(fn (Builder $q) => LiveList::whereWords($q, $search, ['subject', 'number', 'message']))
            ->latest()->orderByDesc('id');
        $openTicket = (int) $request->query('ticket', 0);
        $page = null;
        if ($openTicket && ! $request->has('page') && ($open = (clone $found)->find($openTicket))) {
            $newer = (clone $found)->where(fn (Builder $q) => $q->where('created_at', '>', $open->created_at)
                ->orWhere(fn (Builder $q) => $q->where('created_at', $open->created_at)->where('id', '>', $open->id)))->count();
            $page = intdiv($newer, self::PER_PAGE) + 1;
        }

        return LiveList::respond($request, view('app.support', [
            'tickets' => $found->with('messages')->paginate(self::PER_PAGE, ['*'], 'page', $page)->withQueryString(),
            'ticketCount' => $mine->count(),
            'search' => $search,
            'categories' => SupportTicket::CATEGORIES,
            'openTicket' => $openTicket,
        ]), 'tickets');
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate($this->rules(false));

        $ticket = $this->open([
            'user_id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'category' => $data['category'],
            'subject' => $data['subject'],
            'message' => $data['message'],
        ], $user->axisRef());

        return redirect()->route('support.index')->with('success', $ticket->number
            ? 'Ticket #'.$ticket->number.' is open. We usually answer within one business day, here and by e-mail.'
            : 'Ticket received. It reaches our team in a moment, and we usually answer within one business day.');
    }

    /** The customer answers in one of their threads. */
    public function reply(Request $request, SupportTicket $ticket): RedirectResponse
    {
        abort_unless($ticket->user_id === $request->user()->id, 404);
        $data = $request->validateWithBag('reply'.$ticket->id, ['body' => ['required', 'string', 'min:2', 'max:5000']]);

        $message = $this->threads->customerReply($ticket, trim($data['body']));
        $back = redirect()->to(route('support.index', ['ticket' => $ticket->id]).'#ticket-'.$ticket->id);

        return $back->with('success', $message->status === 'sent'
            ? 'Reply sent. We\'ll answer by e-mail and here.'
            : 'Reply saved. It goes to our team as soon as we can reach them.');
    }

    /** The public contact form on the website (no login; a honeypot keeps bots out). */
    public function contact(Request $request): RedirectResponse
    {
        if (filled($request->input('website'))) {
            return back()->with('success', 'Thanks! Your message is on its way.');
        }

        $data = $request->validate($this->rules(true));
        $ticket = $this->open($data + ['user_id' => $request->user()?->id], $request->user()?->axisRef());

        return back()->with('success', 'Thanks, '.explode(' ', trim($data['name']))[0].'! We got your message'.($ticket->number ? ' ('.$ticket->number.')' : '').' and will reply to '.$data['email'].'.');
    }

    /** meetly:sync: tickets, then thread replies, that waited while DS AXIS was away. */
    public function sendQueued(): int
    {
        $sent = 0;
        SupportTicket::query()->where('status', 'queued')->where('created_at', '>', now()->subDays(7))->limit(20)->get()
            ->each(function (SupportTicket $ticket) use (&$sent) {
                if ($this->forward($ticket, $ticket->user?->axisRef())) {
                    $sent++;
                }
            });

        return $sent + $this->threads->sendQueued();
    }

    private function rules(bool $guest): array
    {
        return array_filter([
            'name' => $guest ? ['required', 'string', 'max:120'] : null,
            'email' => $guest ? ['required', 'email:rfc', 'max:190'] : null,
            'category' => ['required', Rule::in(array_keys(SupportTicket::CATEGORIES))],
            'subject' => ['required', 'string', 'max:160'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
        ]);
    }

    private function open(array $fields, ?string $ref): SupportTicket
    {
        $ticket = SupportTicket::create($fields + ['status' => 'queued']);
        $this->forward($ticket, $ref);

        return $ticket->fresh();
    }

    private function forward(SupportTicket $ticket, ?string $ref): bool
    {
        $answer = $this->mother->support([
            'ref' => $ref,
            'name' => $ticket->name,
            'email' => $ticket->email,
            'subject' => $ticket->subject,
            'message' => $ticket->message,
            'category' => $ticket->category,
        ]);

        if (! $answer['ok']) {
            return false;
        }
        $ticket->forceFill([
            'status' => 'sent',
            'number' => $answer['data']['number'] ?? null,
            'axis_id' => isset($answer['data']['id']) ? (int) $answer['data']['id'] : null,
        ])->save();

        return true;
    }
}
