<?php

namespace App\Services\Teams;

use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Support\TeamPack;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Team accounts: an upgrade on any plan (PHP 349 or US$6 a month, App\Support\TeamPack) that lets an account's owner
 * add people who work in the account. Each member joins with their own LemonJuice account and switches between it
 * and every team they are in (WorkspaceController); while they work in a team, LemonJuice treats them as the owner's
 * account for the parts the owner allowed them (SECTIONS), and never for billing, settings or the team itself
 * (App\Http\Middleware\ActInTeam). Members use the owner's plan.
 *
 *   extend()     a paid "team" item: team accounts run for that many more months
 *   invite()     a member by e-mail, with what they may open (a link to join; the e-mail must match)
 *   accept()     joins with the account that has that e-mail
 *   workspaces() the teams a person may switch to now (joined, paid for, owner not on hold)
 */
final class Teams
{
    /**
     * The parts of an account a member may be given: label, icon, what it covers, and the routes it opens.
     *
     * @var array<string, array{label: string, icon: string, hint: string, routes: list<string>}>
     */
    public const SECTIONS = [
        'meetings' => ['label' => 'Meetings and webinars', 'icon' => 'video', 'hint' => 'Start, schedule and host them, with their reports, e-mails, polls, AI notes and certificates.',
            'routes' => ['meetings.*', 'webinars.*', 'meet.*', 'meet-rec.*']],
        'bookings' => ['label' => 'Bookings', 'icon' => 'calendar-check', 'hint' => 'Booking pages and the times people booked.', 'routes' => ['bookings.*']],
        'contacts' => ['label' => 'Contacts', 'icon' => 'contact-round', 'hint' => 'Everyone who joined, registered or booked, with tags and fields.', 'routes' => ['contacts.*']],
        'recordings' => ['label' => 'Recordings', 'icon' => 'clapperboard', 'hint' => 'Recordings and the videos put online.', 'routes' => ['recordings.*', 'videos.*']],
        'editor' => ['label' => 'Video tools', 'icon' => 'scissors', 'hint' => 'The video editor (its AI uses the account’s AI credits), the converter and the sound editor.',
            'routes' => ['editor', 'editor.*', 'converter', 'sounds.*']],
        'posts' => ['label' => 'Post calendar', 'icon' => 'calendar-days', 'hint' => 'Videos posted or scheduled on the account’s Pages and channels.', 'routes' => ['posts.*']],
        'decks' => ['label' => 'Decks', 'icon' => 'gallery-horizontal-end', 'hint' => 'Presentation decks.', 'routes' => ['decks.*']],
        'products' => ['label' => 'Products', 'icon' => 'shopping-bag', 'hint' => 'Products to sell in meetings and their reports.', 'routes' => ['products.*']],
        'certificates' => ['label' => 'Certificates', 'icon' => 'award', 'hint' => 'Certificate designs.', 'routes' => ['certificates.*']],
    ];

    /** Pages every member may open in a team: the dashboard, and the account's library files the other parts use. */
    public const SHARED_ROUTES = ['dashboard', 'media.*'];

    /** Pages that stay the person's own while they work in a team. */
    public const PERSONAL_ROUTES = ['logout', 'support.*', 'workspaces.*', 'team.join', 'team.accept', 'theme.update', 'verification.*', 'admin.*', 'two-factor.*'];

    /** The section a signed-in page belongs to, if any. */
    public static function sectionFor(string $routeName): ?string
    {
        foreach (self::SECTIONS as $key => $section) {
            if (Str::is($section['routes'], $routeName)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The sections asked for, in their usual order, only known ones.
     *
     * @param  array<int, mixed>  $sections
     * @return list<string>
     */
    public static function cleanSections(array $sections): array
    {
        return array_values(array_intersect(array_keys(self::SECTIONS), array_map('strval', $sections)));
    }

    /** The owner's team, made the first time (named after their brand, else them). */
    public function forOwner(User $owner): Team
    {
        $brand = trim((string) ($owner->brandSettings()['name'] ?? ''));

        // the brand name falls back to the owner's own name: then "Andrea’s team" reads better
        return Team::firstOrCreate(['owner_id' => $owner->id], [
            'name' => mb_substr($brand !== '' && $brand !== trim($owner->name) ? $brand : $owner->firstName().'’s team', 0, 80),
        ]);
    }

    /** A paid "team" item: team accounts run for $months more months (from when they end, or from now). */
    public function extend(User $owner, int $months): void
    {
        $now = CarbonImmutable::now();
        $from = $owner->team_ends_at && $owner->team_ends_at->isFuture() ? CarbonImmutable::instance($owner->team_ends_at) : $now;
        $owner->forceFill(['team_ends_at' => $from->addMonthsNoOverflow(max(1, $months))])->save();
        $this->forOwner($owner);
    }

    /**
     * A refunded "team" item: team accounts run $months less. They end now at the latest (members go back to their
     * own accounts on their next page); an end already past stays where it was.
     */
    public function shorten(User $owner, int $months): void
    {
        if ($owner->team_ends_at) {
            $this->endTeamAt($owner, CarbonImmutable::instance($owner->team_ends_at)->subMonthsNoOverflow(max(1, $months)));
        }
    }

    /** Part of a refunded "team" item: team accounts run $seconds less (ending now at the latest, as above). */
    public function shortenBy(User $owner, int $seconds): void
    {
        if ($owner->team_ends_at && $seconds > 0) {
            $this->endTeamAt($owner, CarbonImmutable::instance($owner->team_ends_at)->subSeconds($seconds));
        }
    }

    private function endTeamAt(User $owner, CarbonImmutable $endsAt): void
    {
        $floor = CarbonImmutable::instance($owner->team_ends_at)->min(CarbonImmutable::now());
        $owner->forceFill(['team_ends_at' => $endsAt->max($floor)])->save();
    }

    public function isRunning(User $owner): bool
    {
        return ! $owner->isSuspended() && $owner->team_ends_at?->isFuture() === true;
    }

    /** Members and invitations that take a seat. */
    public function seatsUsed(Team $team): int
    {
        return $team->members()->count();
    }

    /**
     * Invites someone by e-mail (inviting them again gives a new link and the sections asked for now).
     *
     * @param  list<string>  $sections
     * @return array{member: TeamMember, token: string}
     */
    public function invite(Team $team, string $email, array $sections): array
    {
        $email = mb_strtolower(trim($email));
        $owner = $team->owner;
        if (! $owner || ! $this->isRunning($owner)) {
            throw new RuntimeException('Team accounts are not running. Renew them first.');
        }
        if ($email === mb_strtolower($owner->email)) {
            throw new RuntimeException('That is your own e-mail. Invite the people who work with you.');
        }
        $member = $team->members()->where('email', $email)->first();
        if ($member?->isActive()) {
            throw new RuntimeException($email.' is already in your team. Change what they can open below.');
        }
        $seats = TeamPack::pricing()['seats'];
        if (! $member && $this->seatsUsed($team) >= $seats) {
            throw new RuntimeException('Your team is full ('.TeamPack::seatsLabel($seats).'). Remove someone first.');
        }
        $token = Str::random(40);
        $member ??= new TeamMember(['team_id' => $team->id, 'email' => $email]);
        $member->fill([
            'sections' => self::cleanSections($sections),
            'status' => TeamMember::INVITED,
            'token_hash' => hash('sha256', $token),
            'invited_at' => now(),
        ])->save();

        return ['member' => $member, 'token' => $token];
    }

    /** A new link for an invitation (the old one stops working). */
    public function newLink(TeamMember $member): string
    {
        $token = Str::random(40);
        $member->forceFill(['token_hash' => hash('sha256', $token), 'invited_at' => now()])->save();

        return $token;
    }

    /** The invitation a link is for, while it is waiting. */
    public function invitation(string $token): ?TeamMember
    {
        if (! preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            return null;
        }

        return TeamMember::query()->with('team.owner')->where('status', TeamMember::INVITED)->where('token_hash', hash('sha256', $token))->first();
    }

    /**
     * Invitations waiting for this person's e-mail (they may join from the list of their accounts).
     *
     * @return Collection<int, TeamMember>
     */
    public function invitationsFor(User $user): Collection
    {
        if (! $user->hasVerifiedEmail()) {
            return collect();
        }

        return TeamMember::query()->with('team.owner')->where('status', TeamMember::INVITED)->where('email', mb_strtolower($user->email))->get()
            ->filter(fn (TeamMember $m) => $m->team?->isRunning() && (int) $m->team->owner_id !== (int) $user->id)->values();
    }

    /** Joins a team with the account whose e-mail the invitation was sent to. */
    public function accept(TeamMember $invite, User $user): TeamMember
    {
        $team = $invite->team;
        if (! $team || ! $team->isRunning()) {
            throw new RuntimeException('That team is not open just now. Ask whoever invited you.');
        }
        if ((int) $team->owner_id === (int) $user->id) {
            throw new RuntimeException('That is your own team.');
        }
        if (mb_strtolower($user->email) !== mb_strtolower($invite->email)) {
            throw new RuntimeException('This invitation is for '.$invite->email.'. Sign in with that e-mail, or ask '.$team->owner->firstName().' to invite '.$user->email.'.');
        }
        $invite->forceFill(['user_id' => $user->id, 'status' => TeamMember::ACTIVE, 'token_hash' => null, 'joined_at' => now()])->save();

        return $invite;
    }

    /**
     * The teams this person may work in now, by name.
     *
     * @return Collection<int, TeamMember>
     */
    public function workspaces(User $user): Collection
    {
        return TeamMember::query()->active()->where('user_id', $user->id)->with('team.owner')->get()
            ->filter(fn (TeamMember $m) => $m->team?->isRunning())
            ->sortBy(fn (TeamMember $m) => mb_strtolower($m->team->name))->values();
    }

    /** One of this person's teams, if they may work in it now. */
    public function membership(User $user, int $memberId): ?TeamMember
    {
        $member = TeamMember::query()->active()->whereKey($memberId)->where('user_id', $user->id)->with('team.owner')->first();

        return $member?->team?->isRunning() ? $member : null;
    }
}
