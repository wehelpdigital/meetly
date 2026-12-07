<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Services\Mother\MotherClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Help & support. Messages are kept here and forwarded to the support desk in
 * DS AXIS (POST /support); when DS AXIS can't be reached the ticket stays
 * "queued" and the scheduler sends it later (meetly:sync).
 */
class SupportController extends Controller
{
    public function __construct(private MotherClient $mother) {}

    public function index(Request $request): View
    {
        return view('app.support', [
            'tickets' => SupportTicket::query()->where('user_id', $request->user()->id)->latest()->limit(20)->get(),
            'categories' => SupportTicket::CATEGORIES,
        ]);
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
            ? 'Message sent — your ticket number is '.$ticket->number.'. We usually answer within one business day.'
            : 'Message received. We usually answer within one business day.');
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

    public function sendQueued(): int
    {
        $sent = 0;
        SupportTicket::query()->where('status', 'queued')->where('created_at', '>', now()->subDays(7))->limit(20)->get()
            ->each(function (SupportTicket $ticket) use (&$sent) {
                if ($this->forward($ticket, $ticket->user?->axisRef())) {
                    $sent++;
                }
            });

        return $sent;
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
        $ticket->forceFill(['status' => 'sent', 'number' => $answer['data']['number'] ?? null])->save();

        return true;
    }
}
