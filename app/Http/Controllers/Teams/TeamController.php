<?php

namespace App\Http\Controllers\Teams;

use App\Http\Controllers\Controller;
use App\Mail\TeamInviteMail;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\Teams\Teams;
use App\Support\SafeErrors;
use App\Support\TeamPack;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Team: the owner's side of team accounts (App\Services\Teams\Teams), in their own account only.
 *
 *   index          the upgrade (price, buy for 1 or 12 months through Billing's checkout), the team's name, the
 *                  members and invitations with what each may open, the seats used
 *   update         the team's name (what members see when they switch)
 *   storeMember    invites by e-mail (an e-mail with the link, and the link shown once to send it another way)
 *   updateMember   what a member may open
 *   destroyMember  removes a member or an invitation (their access ends at once)
 *   newLink        a new link for an invitation (the old one stops working)
 */
class TeamController extends Controller
{
    public function __construct(private Teams $teams) {}

    public function index(Request $request): View
    {
        $owner = $request->user();
        $team = $owner->team()->first();
        $running = $this->teams->isRunning($owner);

        return view('teams.index', [
            'owner' => $owner,
            'team' => $team,
            'running' => $running,
            'endsAt' => $owner->team_ends_at,
            'members' => $team ? $team->members()->with('user')->orderByRaw("status = 'active' desc")->orderBy('email')->get() : collect(),
            'pack' => TeamPack::pricing(),
            'sections' => Teams::SECTIONS,
            'suspended' => $owner->isSuspended(),
            'link' => session('teamInviteLink'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $team = $this->teams->forOwner($request->user());
        $team->update(['name' => trim($data['name'])]);

        return $this->back()->with('success', 'Saved. Members see “'.$team->name.'” when they switch to it.');
    }

    public function storeMember(Request $request): RedirectResponse
    {
        $owner = $request->user();
        if ($owner->isSuspended()) {
            return $this->back()->with('error', 'Your account is on hold, so you can’t invite anyone right now.');
        }
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:190'],
            'sections' => ['required', 'array', 'min:1'],
            'sections.*' => ['string', Rule::in(array_keys(Teams::SECTIONS))],
        ], ['sections.required' => 'Tick at least one thing they may open.', 'sections.min' => 'Tick at least one thing they may open.']);

        try {
            $team = $this->teams->forOwner($owner);
            ['member' => $member, 'token' => $token] = $this->teams->invite($team, $data['email'], $data['sections']);
        } catch (Throwable $e) {
            return $this->back()->withInput()->with('error', SafeErrors::say($e, 'The invitation could not be made. Try again in a moment.'));
        }
        $url = route('team.join', $token);
        Mail::to($member->email)->send(new TeamInviteMail($team, $owner, $url));

        return $this->back()->with('success', 'Invitation sent to '.$member->email.'.')->with('teamInviteLink', ['email' => $member->email, 'url' => $url]);
    }

    public function updateMember(Request $request, int $member): RedirectResponse
    {
        $row = $this->member($request->user(), $member);
        $data = $request->validate([
            'sections' => ['nullable', 'array'],
            'sections.*' => ['string', Rule::in(array_keys(Teams::SECTIONS))],
        ]);
        $sections = Teams::cleanSections((array) ($data['sections'] ?? []));
        if ($sections === []) {
            return $this->back()->with('error', 'Tick at least one thing they may open, or remove them from the team.');
        }
        $row->update(['sections' => $sections]);

        return $this->back()->with('success', 'Saved what '.($row->user?->name ?? $row->email).' can open.');
    }

    public function destroyMember(Request $request, int $member): RedirectResponse
    {
        $row = $this->member($request->user(), $member);
        $who = $row->user?->name ?? $row->email;
        $row->delete();

        return $this->back()->with('success', $who.' is no longer in your team.');
    }

    public function newLink(Request $request, int $member): RedirectResponse
    {
        $owner = $request->user();
        $row = $this->member($owner, $member);
        if ($row->isActive()) {
            return $this->back()->with('error', ($row->user?->name ?? $row->email).' already joined.');
        }
        if (! $this->teams->isRunning($owner)) {
            return $this->back()->with('error', 'Team accounts are not running. Renew them first.');
        }
        $url = route('team.join', $this->teams->newLink($row));
        Mail::to($row->email)->send(new TeamInviteMail($row->team, $owner, $url));

        return $this->back()->with('success', 'A new invitation went to '.$row->email.'. The old link no longer works.')->with('teamInviteLink', ['email' => $row->email, 'url' => $url]);
    }

    /** One of the owner's members or invitations (another team's is not found). */
    private function member(User $owner, int $id): TeamMember
    {
        return TeamMember::query()->whereKey($id)->whereHas('team', fn ($q) => $q->where('owner_id', $owner->id))->with(['team', 'user'])->firstOrFail();
    }

    private function back(): RedirectResponse
    {
        return redirect()->route('team.index');
    }
}
