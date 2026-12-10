<?php

namespace Tests\Feature\Billing;

use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSessions;
use App\Services\Usage\UsageMeter;
use App\Support\PaidFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * Admins have no plan limits: they work with the "Admin" plan (Plans::unlimited)
 * whatever plan they hold, get every paid feature, and their rooms grow to the
 * largest size without spending credits; their real plan stays as it is for
 * billing. A suspended admin, and everyone else, keeps their plan's limits.
 */
class AdminNoLimitsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
        $this->withLiveKit();
    }

    public function test_an_admin_has_no_plan_limits_while_their_real_plan_stays_free(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = $admin->currentPlan();
        $meter = app(UsageMeter::class);

        $this->assertSame('free', $admin->planKey());
        $this->assertSame('admin', $plan['key']);
        $this->assertTrue($plan['unlimited']);
        $this->assertSame(100, $plan['maxParticipants']);
        $this->assertSame(1440, $plan['maxMeetingMinutes']);
        $this->assertTrue($plan['aiClips']);
        $this->assertFalse($plan['watermark']);
        $this->assertTrue($admin->isPaying());
        $this->assertTrue(PaidFeatures::allows($admin, 'branding'));
        $this->assertSame(1024 ** 4, $meter->storageCapBytes($admin));
        $this->assertSame(1_000_000, $meter->transcriptionMinutesLeft($admin));
    }

    public function test_a_suspended_admin_and_everyone_else_keep_their_plans_limits(): void
    {
        $suspendedAdmin = User::factory()->admin()->suspended()->create();
        $member = User::factory()->create();

        foreach ([$suspendedAdmin, $member] as $user) {
            $this->assertSame('free', $user->currentPlan()['key']);
            $this->assertFalse($user->currentPlan()['unlimited']);
            $this->assertFalse($user->isPaying());
            $this->assertFalse(PaidFeatures::allows($user, 'branding'));
        }
        $this->assertSame('starter', User::factory()->onPlan('starter')->create()->currentPlan()['key']);
    }

    public function test_an_admin_saves_a_webinar_for_100_people_without_credits(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('meetings.index'))->assertOk()
            ->assertSee('No limits on this admin account.')
            ->assertSee('No credits needed: this admin account has no limits.')
            ->assertDontSee('(uses credits)');
        $this->actingAs($admin)->post(route('meetings.store'), [
            'title' => 'Town hall', 'mode' => 'webinar', 'useCredits' => '1', 'maxPeople' => 100, 'duration' => 480,
        ])->assertSessionHasNoErrors()->assertRedirect(route('meetings.index'));

        $room = MeetRoom::where('usersId', $admin->id)->sole();
        $this->assertSame('webinar', $room->mode);
        $this->assertTrue($room->settingsArray()['useCredits']);
        $this->assertTrue(MeetRooms::canGrow($room));
        $this->assertSame(100, MeetRooms::maxPeople($room));
        $this->assertSame(1440, MeetSessions::lengthMinutes($room));
    }

    public function test_an_admins_big_rooms_spend_no_credits(): void
    {
        $admin = User::factory()->admin()->create();
        $this->giveCredits($admin, 5);
        $room = $this->creditRoom($admin, maxPeople: 50, credits: 0);
        $this->spendLargeRoomMinutes($room, 600);

        $large = app(UsageMeter::class)->largeRoom($admin);
        $this->assertSame(600, $large['used']);
        $this->assertSame(0, $large['overage']);
        $this->assertSame(300, $large['creditLeft']);

        // the host is never shown a credit balance or warned about running out
        $this->joinAsHost($room);
        $session = MeetSession::where('roomId', $room->id)->sole();
        $this->assertNull(MeetSessions::check($room->fresh(), $session)['credits']);
    }

    public function test_a_paid_account_still_needs_credits_for_a_big_room(): void
    {
        $member = User::factory()->onPlan('starter')->create();

        $this->actingAs($member)->post(route('meetings.store'), ['title' => 'Town hall', 'useCredits' => '1', 'maxPeople' => 30, 'duration' => 60])
            ->assertSessionHasErrors('useCredits');
        $this->assertSame(0, MeetRoom::count());
    }

    public function test_the_dashboard_billing_page_and_menu_say_there_are_no_limits(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('No limits on this admin account')
            ->assertSee('Rooms of up to 100 people never use credits on this admin account');
        $this->actingAs($admin)->get(route('billing.index'))->assertOk()
            ->assertSee('Admin')
            ->assertSee('1 TB of storage')
            ->assertSee("Not needed: big rooms on this admin account don't use credits", false);
    }
}
