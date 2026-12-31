<?php

namespace App\Http\Middleware;

use App\Models\MeetRoom;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Services\Teams\TeamContext;
use App\Services\Teams\Teams;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Team accounts: someone who switched to a team (session TeamContext::SESSION) works in its owner's account.
 *
 *   a part of the account the owner gave them   (Teams::SECTIONS, the dashboard and library files): for this request
 *                                               the signed-in user is the owner, so every page shows and changes
 *                                               the owner's meetings, contacts... (TeamContext keeps the person)
 *   the owner's own meeting room                the same, so they host it (with their own name)
 *   their own meeting room                      first to choosing their own account, then back into it
 *   a part they were not given                  back to the dashboard, saying so
 *   their own things                            (Teams::PERSONAL_ROUTES: support, switching, logging out) as themselves
 *   anything else signed in                     (billing, settings, the team itself) refused: it is the owner's alone
 *   public pages                                as themselves
 *
 * A team that ended, or a membership removed, sends them back to their own account. Right after signing in, someone
 * who works in other accounts is asked where to work (TeamContext::CHOOSE).
 */
class ActInTeam
{
    public function __construct(private Teams $teams, private TeamContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->end();
        $person = $request->user();
        if (! $person instanceof User || ! $request->hasSession()) {
            return $next($request);
        }
        $session = $request->session();
        $name = (string) $request->route()?->getName();

        if ($session->get(TeamContext::CHOOSE) && $name === 'dashboard' && $request->isMethod('GET')) {
            $session->forget(TeamContext::CHOOSE);

            return redirect()->route('workspaces.index');
        }

        $memberId = (int) $session->get(TeamContext::SESSION, 0);
        if ($memberId === 0) {
            return $next($request);
        }
        $membership = $this->teams->membership($person, $memberId);
        if (! $membership) {
            $session->forget(TeamContext::SESSION);
            $session->now('error', 'You’re back in your own account: that team is not open to you any more.');

            return $next($request);
        }
        $this->context->begin($person, $membership);
        $route = $request->route();
        $signedIn = $route !== null && in_array('auth', $route->gatherMiddleware(), true);

        if ($name === 'room') {
            $roomOwner = $this->roomOwner($request);
            if ($roomOwner === (int) $membership->team->owner_id && $membership->may('meetings')) {
                return $this->asOwner($request, $next, $person, $membership);
            }
            if ($roomOwner === (int) $person->id) {
                // their own meeting: hosting it in the team would save its recordings and Studio things to the owner
                $session->put(TeamContext::BACK_TO, $request->fullUrl());

                return redirect()->route('workspaces.index')->with('error', 'That’s your own meeting. Choose your own account to host it.');
            }

            return $next($request);
        }
        if (! $signedIn || Str::is(Teams::PERSONAL_ROUTES, $name)) {
            return $next($request);
        }
        $section = Teams::sectionFor($name);
        if ($section !== null && ! $membership->may($section)) {
            return $this->refuse($request, $membership->team->name.' hasn’t given you '.Teams::SECTIONS[$section]['label'].'. Ask '.$membership->team->owner->firstName().', or switch to your own account.');
        }
        if ($section === null && ! Str::is(Teams::SHARED_ROUTES, $name)) {
            return $this->refuse($request, 'That page belongs to your own account. Switch to it first (the menu at the top left).');
        }

        return $this->asOwner($request, $next, $person, $membership);
    }

    /** The request runs as the team's owner; the person is signed in again before the next one. */
    private function asOwner(Request $request, Closure $next, User $person, TeamMember $membership): Response
    {
        if (! $membership->last_seen_at || $membership->last_seen_at->lt(now()->subMinutes(5))) {
            $membership->forceFill(['last_seen_at' => now()])->saveQuietly();
        }
        Auth::guard()->setUser($membership->team->owner);
        try {
            return $next($request);
        } finally {
            Auth::guard()->setUser($person);
        }
    }

    /** Whose meeting room is being opened (null: no such room)? */
    private function roomOwner(Request $request): ?int
    {
        $code = MeetRooms::normalizeCode((string) $request->route('code'));
        $owner = $code ? MeetRoom::active()->where('code', $code)->value('usersId') : null;

        return $owner === null ? null : (int) $owner;
    }

    private function refuse(Request $request, string $message): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'message' => $message], 403);
        }

        return redirect()->route('dashboard')->with('error', $message);
    }
}
