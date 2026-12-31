<?php

namespace App\Http\Controllers\Teams;

use App\Http\Controllers\Controller;
use App\Models\TeamMember;
use App\Services\Teams\TeamContext;
use App\Services\Teams\Teams;
use App\Support\SafeErrors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * The member's side of team accounts (App\Services\Teams\Teams):
 *
 *   index         their own account and each team they may work in, and invitations waiting for their e-mail (also
 *                 shown right after signing in, when there is a choice)
 *   switch        work in a team (TeamContext::SESSION) or in their own account
 *   join/accept   an invitation link: who invited them and to what; signed in with the invited e-mail, they join
 *                 and start working in the team
 *   acceptByEmail joins a team that invited their (confirmed) e-mail, from the list
 *   leave         leaves a team
 */
class WorkspaceController extends Controller
{
    public function __construct(private Teams $teams, private TeamContext $context) {}

    public function index(Request $request): View
    {
        $person = $request->user();
        $request->session()->forget(TeamContext::CHOOSE);

        return view('teams.workspaces', [
            'person' => $person,
            'workspaces' => $this->teams->workspaces($person),
            'invitations' => $this->teams->invitationsFor($person),
            'current' => $this->context->membership()?->id,
        ]);
    }

    public function switch(Request $request): RedirectResponse
    {
        $person = $request->user();
        $request->session()->forget(TeamContext::CHOOSE);
        $to = (string) $request->input('workspace');
        $backTo = $request->session()->pull(TeamContext::BACK_TO);
        if ($to === 'own') {
            $request->session()->forget(TeamContext::SESSION);
            $ownMeeting = is_string($backTo) && str_starts_with($backTo, url('/m/')) ? $backTo : null;

            return redirect()->to($ownMeeting ?? route('dashboard'))->with('success', 'You’re in your own account.');
        }
        $membership = ctype_digit($to) ? $this->teams->membership($person, (int) $to) : null;
        if (! $membership) {
            return redirect()->route('workspaces.index')->with('error', 'That team is not open to you just now.');
        }
        $request->session()->put(TeamContext::SESSION, $membership->id);

        return redirect()->route('dashboard')->with('success', 'You’re working in '.$membership->team->name.'.');
    }

    public function join(Request $request, string $token): View|RedirectResponse
    {
        $invite = $this->teams->invitation($token);
        $person = $request->user();
        if (! $person && $invite) {
            // after logging in or confirming a new account's e-mail, back here
            $request->session()->put('url.intended', route('team.join', $token));
        }

        return view('teams.join', [
            'invite' => $invite,
            'token' => $token,
            'person' => $person,
            'open' => $invite?->team?->isRunning() ?? false,
            'matches' => $person && $invite && mb_strtolower($person->email) === mb_strtolower($invite->email),
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invite = $this->teams->invitation($token);
        if (! $invite) {
            return redirect()->route('workspaces.index')->with('error', 'That invitation was already used or replaced. Ask for a new one.');
        }

        return $this->joined($request, $invite);
    }

    public function acceptByEmail(Request $request, int $member): RedirectResponse
    {
        $invite = $this->teams->invitationsFor($request->user())->firstWhere('id', $member);
        if (! $invite) {
            return redirect()->route('workspaces.index')->with('error', 'That invitation is not waiting for you any more.');
        }

        return $this->joined($request, $invite);
    }

    public function leave(Request $request, int $member): RedirectResponse
    {
        $row = TeamMember::query()->whereKey($member)->where('user_id', $request->user()->id)->with('team')->firstOrFail();
        $name = $row->team?->name ?? 'the team';
        if ((int) $request->session()->get(TeamContext::SESSION) === $row->id) {
            $request->session()->forget(TeamContext::SESSION);
        }
        $row->delete();

        return redirect()->route('workspaces.index')->with('success', 'You left '.$name.'.');
    }

    private function joined(Request $request, TeamMember $invite): RedirectResponse
    {
        try {
            $membership = $this->teams->accept($invite, $request->user());
        } catch (Throwable $e) {
            return redirect()->route('workspaces.index')->with('error', SafeErrors::say($e, 'You could not join just now. Try again in a moment.'));
        }
        $request->session()->put(TeamContext::SESSION, $membership->id);

        return redirect()->route('dashboard')->with('success', 'Welcome to '.$membership->team->name.'! You’re working in it now: switch back to your own account any time from the menu.');
    }
}
