<?php

namespace App\Services\Teams;

use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;

/**
 * Who is really here while someone works in a team (App\Http\Middleware\ActInTeam). On the team's pages the
 * signed-in user is the team's owner for the request; this keeps the person (their own name in a meeting, their own
 * picture and menu) and their membership (what they may open), on every page while they are in the team. In their
 * own account it is empty and person() is the signed-in user.
 */
final class TeamContext
{
    /** The session key of the team someone switched to (their team_members id). */
    public const SESSION = 'team.member';

    /** The session key that sends someone who works in other accounts to choose one after signing in. */
    public const CHOOSE = 'team.choose';

    /** The session key of their own meeting they opened while in a team: choosing their own account goes back to it. */
    public const BACK_TO = 'team.backTo';

    private ?User $person = null;

    private ?TeamMember $membership = null;

    public function begin(User $person, TeamMember $membership): void
    {
        $this->person = $person;
        $this->membership = $membership;
    }

    public function end(): void
    {
        $this->person = null;
        $this->membership = null;
    }

    /** Working in someone else's account just now? */
    public function acting(): bool
    {
        return $this->membership !== null;
    }

    /** The person signed in (in a team: themselves, not the owner). */
    public function person(): ?User
    {
        return $this->person ?? auth()->user();
    }

    public function membership(): ?TeamMember
    {
        return $this->membership;
    }

    public function team(): ?Team
    {
        return $this->membership?->team;
    }

    /** May they open this part of the account (always, in their own)? */
    public function may(string $section): bool
    {
        return $this->membership === null || $this->membership->may($section);
    }
}
