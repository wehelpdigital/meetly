<?php

namespace Tests\Feature\Teams;

use App\Mail\TeamInviteMail;
use App\Models\CrmContact;
use App\Models\MeetRoom;
use App\Models\Payment;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use App\Services\Meet\MeetRooms;
use App\Services\Teams\TeamContext;
use App\Services\Teams\Teams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithAxis;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * Team accounts: the owner buys the upgrade (PHP 349 a month through DS AXIS), invites people by e-mail with what each
 * may open, and they join with their own accounts. A member switches between their own account and each team; in a
 * team they see and change the owner's meetings, contacts... only in the parts they were given, never billing,
 * settings or the team, and they host the owner's meetings with their own name. Ending the upgrade or removing them
 * sends them back to their own account.
 */
class TeamAccountsTest extends TestCase
{
    use InteractsWithAxis;
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    /** @return array{0: Team, 1: TeamMember, 2: User} the team, a member's membership, and the member */
    private function teamWithMember(array $sections = ['meetings', 'contacts']): array
    {
        $team = Team::factory()->create(['name' => 'Santos Dental']);
        $member = User::factory()->create(['name' => 'Ana Reyes']);
        $membership = TeamMember::factory()->for($team)->for($member)->only($sections)->create();

        return [$team, $membership, $member];
    }

    /** The member, signed in and working in the team. */
    private function inTeam(User $member, TeamMember $membership): static
    {
        return $this->actingAs($member)->withSession([TeamContext::SESSION => $membership->id]);
    }

    public function test_the_team_page_offers_the_upgrade(): void
    {
        $this->linkAxis();
        $this->fakeAxis();

        $this->actingAs(User::factory()->create())->get(route('team.index'))->assertOk()
            ->assertSee('Team accounts')
            ->assertSee('₱349')
            ->assertSee('Buy 1 month · ₱349')
            ->assertSee('Buy 12 months · ₱4,188')
            ->assertSee('Add up to 10 members');
    }

    public function test_buying_team_accounts_goes_through_axis_and_paid_months_add_up(): void
    {
        $this->linkAxis();
        $owner = User::factory()->create(['name' => 'Andrea Cruz']);
        $data = $this->axisPayment($owner, ['item' => ['type' => 'team', 'months' => 1, 'seats' => 10], 'title' => 'LemonJuice team accounts — 1 month', 'amount' => 349]);
        $this->fakeAxis(['/checkouts' => Http::response(['data' => $data], 201)]);

        $this->actingAs($owner)->post(route('billing.checkout'), ['type' => 'team', 'teamMonths' => 1])->assertRedirect(route('pay.show', $data['token']));

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/checkouts') && $request['item'] === ['type' => 'team', 'months' => 1]);
        $payment = Payment::sole();
        $this->assertSame(['team', 1, 'team'], [$payment->item_type, $payment->months, $payment->billingSection()]);
        $this->actingAs($owner)->get(route('pay.show', $data['token']))->assertOk()->assertSee('Up to 10 members working in your account');

        $this->freezeSecond();
        $subscriptions = app(Subscriptions::class);
        $paid = $subscriptions->sync($owner, ['status' => 'paid', 'paidAt' => now()->toIso8601String()] + $data);
        $subscriptions->apply($paid);
        $this->assertTrue($owner->fresh()->team_ends_at->equalTo(now()->addMonthNoOverflow()));
        $this->assertSame('Andrea’s team', $owner->fresh()->team->name);   // no brand name of their own yet

        $year = $this->axisPayment($owner, ['token' => 'tok'.str_repeat('B', 29), 'status' => 'paid', 'item' => ['type' => 'team', 'months' => 12], 'title' => 'LemonJuice team accounts — 1 year', 'amount' => 4188, 'paidAt' => now()->toIso8601String()]);
        $subscriptions->sync($owner, $year);
        $this->assertTrue($owner->fresh()->team_ends_at->equalTo(now()->addMonthNoOverflow()->addMonthsNoOverflow(12)));
    }

    public function test_a_team_is_named_after_the_owners_brand(): void
    {
        $owner = User::factory()->create(['name' => 'Andrea Cruz', 'brand' => ['name' => 'Cruz Dental']]);

        app(Teams::class)->extend($owner, 1);

        $this->assertSame('Cruz Dental', $owner->fresh()->team->name);
    }

    public function test_a_refund_from_axis_ends_the_team_accounts_it_paid_for(): void
    {
        $this->linkAxis();
        Http::fake();
        $this->freezeSecond();
        [$team, $membership, $member] = $this->teamWithMember();
        $owner = $team->owner;
        $owner->forceFill(['team_ends_at' => null])->save();
        $this->meetRoom($owner, ['title' => 'Clinic huddle']);
        $paid = $this->axisPayment($owner, ['status' => 'paid', 'paidAt' => now()->toIso8601String(), 'item' => ['type' => 'team', 'months' => 1], 'title' => 'LemonJuice team accounts — 1 month', 'amount' => 349]);

        $this->axisPost('/api/axis/v1/events', ['id' => 'evt_paid', 'type' => 'payment.updated', 'data' => $paid])->assertOk();
        $this->inTeam($member, $membership)->get(route('meetings.index'))->assertOk()->assertSee('Clinic huddle');

        $this->axisPost('/api/axis/v1/events', ['id' => 'evt_refund', 'type' => 'payment.updated', 'data' => ['status' => 'refunded', 'note' => 'Sent back to your GCash.'] + $paid])->assertOk();

        $payment = Payment::sole();
        $this->assertSame(['refunded', 'Refunded'], [$payment->status, $payment->statusLabel()]);
        $this->assertTrue($payment->refunded_at->equalTo(now()));
        $this->assertTrue($owner->fresh()->team_ends_at->equalTo(now()));
        $this->inTeam($member, $membership)->get(route('meetings.index'))->assertOk()->assertDontSee('Clinic huddle')
            ->assertSee('You’re back in your own account');

        // the paid event delivered again late never gives the month back
        $this->axisPost('/api/axis/v1/events', ['id' => 'evt_paid_late', 'type' => 'payment.updated', 'data' => $paid])->assertOk();
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertTrue($owner->fresh()->team_ends_at->equalTo(now()));
    }

    public function test_a_refund_takes_back_only_its_own_months(): void
    {
        $this->freezeSecond();
        $owner = User::factory()->create();
        $subscriptions = app(Subscriptions::class);
        $month = $this->axisPayment($owner, ['status' => 'paid', 'paidAt' => now()->toIso8601String(), 'item' => ['type' => 'team', 'months' => 1]]);
        $year = $this->axisPayment($owner, ['token' => 'tok'.str_repeat('B', 29), 'status' => 'paid', 'paidAt' => now()->toIso8601String(), 'item' => ['type' => 'team', 'months' => 12]]);
        $subscriptions->sync($owner, $month);
        $subscriptions->sync($owner, $year);

        $subscriptions->sync($owner, ['status' => 'refunded'] + $month);
        $subscriptions->sync($owner, ['status' => 'refunded'] + $month);   // told twice, taken once

        $this->assertTrue($owner->fresh()->team_ends_at->equalTo(now()->addMonthNoOverflow()->addMonthsNoOverflow(12)->subMonthNoOverflow()));
        $this->assertTrue(app(Teams::class)->isRunning($owner->fresh()));
    }

    public function test_a_refund_takes_back_nothing_it_did_not_give(): void
    {
        $this->freezeSecond();
        $owner = User::factory()->create(['team_ends_at' => now()->addMonth()]);
        $subscriptions = app(Subscriptions::class);

        // never paid, so never applied
        $subscriptions->sync($owner, $this->axisPayment($owner, ['status' => 'refunded', 'item' => ['type' => 'team', 'months' => 1]]));
        // a plan is taken back by hand in DS AXIS
        $starter = $this->axisPayment($owner, ['token' => 'tok'.str_repeat('C', 29), 'status' => 'paid', 'paidAt' => now()->toIso8601String()]);
        $subscriptions->sync($owner, $starter);
        $plan = $subscriptions->sync($owner, ['status' => 'refunded'] + $starter);

        $this->assertTrue($owner->fresh()->team_ends_at->equalTo(now()->addMonth()));
        $this->assertSame('starter', $owner->fresh()->planKey());
        $this->assertTrue($owner->fresh()->plan_ends_at->equalTo(now()->addMonthNoOverflow()));
        $this->assertSame('refunded', $plan->status);
        $this->assertNotNull($plan->refunded_at);
    }

    public function test_other_lengths_are_refused(): void
    {
        $this->linkAxis();
        $this->fakeAxis();

        $this->actingAs(User::factory()->create())->post(route('billing.checkout'), ['type' => 'team', 'teamMonths' => 3])->assertSessionHasErrors('teamMonths');
        $this->assertSame(0, Payment::count());
    }

    public function test_the_owner_invites_someone_with_what_they_may_open(): void
    {
        $team = Team::factory()->create(['name' => 'Santos Dental']);

        $this->actingAs($team->owner)->post(route('team.members.store'), ['email' => 'Ana@Example.com', 'sections' => ['meetings', 'bookings', 'nope']])
            ->assertSessionHasErrors('sections.2');

        $this->actingAs($team->owner)->post(route('team.members.store'), ['email' => 'Ana@Example.com', 'sections' => ['meetings', 'bookings']])
            ->assertRedirect(route('team.index'))
            ->assertSessionHas('success', 'Invitation sent to ana@example.com.');

        $invite = TeamMember::sole();
        $this->assertSame(['ana@example.com', TeamMember::INVITED, ['meetings', 'bookings']], [$invite->email, $invite->status, $invite->sections]);
        Mail::assertQueued(TeamInviteMail::class, fn (TeamInviteMail $mail) => $mail->hasTo('ana@example.com') && str_contains($mail->url, '/team/join/'));
        $this->get(route('team.index'))->assertSee('The link for ana@example.com')->assertSee('hasn’t joined yet');
    }

    public function test_invitations_stop_at_the_seats_and_need_running_team_accounts(): void
    {
        config(['plans.team_pack.seats' => 1]);
        $team = Team::factory()->create();
        TeamMember::factory()->for($team)->invited('first@example.com')->create();

        $this->actingAs($team->owner)->post(route('team.members.store'), ['email' => 'second@example.com', 'sections' => ['meetings']])
            ->assertSessionHas('error', 'Your team is full (1 member). Remove someone first.');
        $this->post(route('team.members.store'), ['email' => $team->owner->email, 'sections' => ['meetings']])
            ->assertSessionHas('error', 'That is your own e-mail. Invite the people who work with you.');

        $team->owner->forceFill(['team_ends_at' => now()->subDay()])->save();
        $this->post(route('team.members.store'), ['email' => 'first@example.com', 'sections' => ['meetings']])
            ->assertSessionHas('error', 'Team accounts are not running. Renew them first.');
        $this->assertSame(1, TeamMember::count());
    }

    public function test_the_invitation_link_works_only_for_the_invited_e_mail(): void
    {
        $team = Team::factory()->create(['name' => 'Santos Dental']);
        $invite = TeamMember::factory()->for($team)->invited('ana@example.com')->create();

        $this->get(route('team.join', 'invite-token'))->assertNotFound();
        $this->get(route('team.join', str_repeat('x', 40)))->assertOk()->assertSee('This invitation can’t be used');
        $token = str_repeat('a', 40);
        $invite->forceFill(['token_hash' => hash('sha256', $token)])->save();

        $this->get(route('team.join', $token))->assertOk()->assertSee('Join Santos Dental')->assertSee('Log in to join');
        $this->assertSame(route('team.join', $token), session('url.intended'));

        $this->actingAs(User::factory()->create(['email' => 'someone@example.com']))->post(route('team.accept', $token))
            ->assertRedirect(route('workspaces.index'))
            ->assertSessionHas('error', 'This invitation is for ana@example.com. Sign in with that e-mail, or ask '.$team->owner->firstName().' to invite someone@example.com.');

        $ana = User::factory()->create(['email' => 'ana@example.com']);
        $this->actingAs($ana)->post(route('team.accept', $token))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas(TeamContext::SESSION, $invite->id);
        $this->assertTrue($invite->fresh()->isActive());
        $this->assertNull($invite->fresh()->token_hash);
        $this->post(route('team.accept', $token))->assertSessionHas('error', 'That invitation was already used or replaced. Ask for a new one.');
    }

    public function test_an_invitation_to_a_confirmed_e_mail_is_joined_from_the_list(): void
    {
        $team = Team::factory()->create(['name' => 'Santos Dental']);
        $invite = TeamMember::factory()->for($team)->invited('ana@example.com')->create();
        $ana = User::factory()->create(['email' => 'ana@example.com']);

        $this->actingAs($ana)->get(route('workspaces.index'))->assertOk()->assertSee('invited you to Santos Dental');
        $this->post(route('workspaces.accept', $invite->id))->assertRedirect(route('dashboard'));

        $this->assertTrue($invite->fresh()->isActive());
        $this->actingAs(User::factory()->create())->post(route('workspaces.accept', $invite->id))->assertSessionHas('error');
    }

    public function test_after_signing_in_someone_in_a_team_chooses_where_to_work(): void
    {
        [, , $member] = $this->teamWithMember();
        $member->forceFill(['password' => 'secret-pass'])->save();

        $this->post(route('login'), ['email' => $member->email, 'password' => 'secret-pass'])->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertRedirect(route('workspaces.index'));
        $this->get(route('workspaces.index'))->assertOk()->assertSee('Where do you want to work?')->assertSee('Your own account')->assertSee('Santos Dental');
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_a_member_switches_to_the_team_and_back(): void
    {
        [$team, $membership, $member] = $this->teamWithMember();

        $this->actingAs($member)->post(route('workspaces.switch'), ['workspace' => (string) $membership->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas(TeamContext::SESSION, $membership->id);
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('You’re working in')->assertSee('Santos Dental')
            ->assertSee('Ana Reyes')            // their own name in the menu
            ->assertSee(', Ana')                // and in the greeting
            ->assertSee('The team’s plan')
            ->assertDontSee(route('billing.index'))
            ->assertDontSee('Plan & billing')
            ->assertDontSee('Profile & settings');

        $this->post(route('workspaces.switch'), ['workspace' => 'own'])->assertSessionMissing(TeamContext::SESSION);
        $this->actingAs(User::factory()->create())->post(route('workspaces.switch'), ['workspace' => (string) $membership->id])
            ->assertRedirect(route('workspaces.index'))->assertSessionMissing(TeamContext::SESSION);
    }

    public function test_in_a_team_they_see_and_change_the_owners_things(): void
    {
        [$team, $membership, $member] = $this->teamWithMember();
        $this->meetRoom($team->owner, ['title' => 'Clinic huddle']);
        $this->meetRoom($member, ['title' => 'My own call']);
        CrmContact::factory()->for($team->owner, 'owner')->create(['name' => 'Patient Uno']);

        $this->inTeam($member, $membership)->get(route('meetings.index'))->assertOk()->assertSee('Clinic huddle')->assertDontSee('My own call');
        $this->get(route('contacts.index'))->assertOk()->assertSee('Patient Uno');

        $this->post(route('meetings.instant'))->assertRedirect();
        $this->assertSame(2, MeetRoom::where('usersId', $team->owner->id)->count());
        $this->assertSame(1, MeetRoom::where('usersId', $member->id)->count());

        $membership->forceFill(['last_seen_at' => null])->save();
        $this->get(route('meetings.index'));
        $this->assertNotNull($membership->fresh()->last_seen_at);
    }

    public function test_parts_they_were_not_given_billing_settings_and_the_team_stay_closed(): void
    {
        [, $membership, $member] = $this->teamWithMember(['meetings']);

        $this->inTeam($member, $membership)->get(route('contacts.index'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'hasn’t given you Contacts'));
        foreach (['billing.index', 'settings.index', 'team.index', 'streaming.index'] as $route) {
            $this->get(route($route))->assertRedirect(route('dashboard'))
                ->assertSessionHas('error', 'That page belongs to your own account. Switch to it first (the menu at the top left).');
        }
        $this->getJson(route('products.list'))->assertForbidden()->assertJsonPath('success', false);

        // their own help and support stays theirs
        $this->get(route('support.index'))->assertOk();
    }

    public function test_they_host_the_owners_meeting_with_their_own_name(): void
    {
        [$team, $membership, $member] = $this->teamWithMember(['meetings']);
        $room = $this->meetRoom($team->owner);
        $stranger = $this->meetRoom(User::factory()->create());

        $config = $this->roomConfig($this->inTeam($member, $membership)->get(route('room', $room->code))->assertOk()->getContent());
        $this->assertTrue($config['isOwner']);
        $this->assertSame('Ana Reyes', $config['me']['name']);
        $this->assertTrue(MeetRooms::ticketUser($config['ticket'], $room)->is($team->owner));

        // someone else's meeting: just themselves, a guest
        $config = $this->roomConfig($this->get(route('room', $stranger->code))->assertOk()->getContent());
        $this->assertFalse($config['isOwner']);
        $this->assertSame('Ana Reyes', $config['me']['name']);
    }

    public function test_their_own_meeting_opens_after_choosing_their_own_account(): void
    {
        [, $membership, $member] = $this->teamWithMember(['meetings']);
        $own = $this->meetRoom($member);

        $this->inTeam($member, $membership)->get(route('room', $own->code))
            ->assertRedirect(route('workspaces.index'))
            ->assertSessionHas('error', 'That’s your own meeting. Choose your own account to host it.');

        $this->post(route('workspaces.switch'), ['workspace' => 'own'])
            ->assertRedirect(route('room', $own->code))
            ->assertSessionMissing(TeamContext::SESSION);
        $config = $this->roomConfig($this->get(route('room', $own->code))->assertOk()->getContent());
        $this->assertTrue($config['isOwner']);
        $this->assertTrue(MeetRooms::ticketUser($config['ticket'], $own)->is($member));
    }

    public function test_without_meetings_they_open_the_owners_room_as_a_guest(): void
    {
        [$team, $membership, $member] = $this->teamWithMember(['contacts']);
        $room = $this->meetRoom($team->owner);

        $config = $this->roomConfig($this->inTeam($member, $membership)->get(route('room', $room->code))->assertOk()->getContent());

        $this->assertFalse($config['isOwner']);
        $this->assertNull($config['ticket']);
    }

    public function test_an_ended_upgrade_or_a_removed_member_goes_back_to_their_own_account(): void
    {
        [$team, $membership, $member] = $this->teamWithMember();
        $this->meetRoom($team->owner, ['title' => 'Clinic huddle']);

        $team->owner->forceFill(['team_ends_at' => now()->subMinute()])->save();
        $this->inTeam($member, $membership)->get(route('meetings.index'))->assertOk()->assertDontSee('Clinic huddle')
            ->assertSee('You’re back in your own account');
        $this->assertNull(session(TeamContext::SESSION));

        $team->owner->forceFill(['team_ends_at' => now()->addMonth()])->save();
        $this->actingAs($team->owner)->delete(route('team.members.destroy', $membership->id))->assertSessionHas('success', 'Ana Reyes is no longer in your team.');
        $this->inTeam($member, $membership)->get(route('meetings.index'))->assertDontSee('Clinic huddle');
    }

    public function test_the_owner_changes_what_a_member_may_open(): void
    {
        [$team, $membership, $member] = $this->teamWithMember(['meetings']);

        $this->actingAs($team->owner)->put(route('team.members.update', $membership->id), ['sections' => ['contacts']])->assertSessionHas('success');
        $this->assertSame(['contacts'], $membership->fresh()->sections);
        $this->put(route('team.members.update', $membership->id), ['sections' => []])->assertSessionHas('error');

        $this->inTeam($member, $membership)->get(route('meetings.index'))->assertRedirect(route('dashboard'));
        $this->get(route('contacts.index'))->assertOk();
    }

    public function test_owners_manage_only_their_own_team(): void
    {
        [, $membership] = $this->teamWithMember();
        $other = Team::factory()->create();

        $this->actingAs($other->owner)->put(route('team.members.update', $membership->id), ['sections' => ['decks']])->assertNotFound();
        $this->delete(route('team.members.destroy', $membership->id))->assertNotFound();
        $this->post(route('team.members.link', $membership->id))->assertNotFound();
        $this->assertSame(['meetings', 'contacts'], $membership->fresh()->sections);
    }

    public function test_a_member_leaves_a_team(): void
    {
        [, $membership, $member] = $this->teamWithMember();

        $this->inTeam($member, $membership)->delete(route('workspaces.leave', $membership->id))
            ->assertRedirect(route('workspaces.index'))
            ->assertSessionMissing(TeamContext::SESSION);

        $this->assertModelMissing($membership);
    }

    public function test_a_new_link_replaces_the_old_one(): void
    {
        $team = Team::factory()->create();
        $invite = TeamMember::factory()->for($team)->invited('ana@example.com')->create();

        $this->actingAs($team->owner)->post(route('team.members.link', $invite->id))->assertSessionHas('teamInviteLink');

        $this->assertNotSame(hash('sha256', 'invite-token'), $invite->fresh()->token_hash);
        Mail::assertQueued(TeamInviteMail::class);
    }

    /** @return array<string, mixed> */
    private function roomConfig(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.MEET = (.+?);</script>#s', $html, $m), 'The page carries window.MEET.');

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
