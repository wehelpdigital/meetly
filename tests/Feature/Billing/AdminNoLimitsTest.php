<?php

namespace Tests\Feature\Billing;

use App\Models\MeetRoom;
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
 * Admins have no plan limits for meetings of up to 10 people: they work with
 * the "Admin" plan (Plans::unlimited) whatever plan they hold and get every
 * paid feature, while their real plan stays as it is for billing. Rooms past
 * 10 people use credits, as on any paid plan. A suspended admin, and everyone
 * else, keeps their plan's limits.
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

    public function test_an_admin_has_no_plan_limits_up_to_10_people_while_their_real_plan_stays_free(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = $admin->currentPlan();
        $meter = app(UsageMeter::class);

        $this->assertSame('free', $admin->planKey());
        $this->assertSame('admin', $plan['key']);
        $this->assertTrue($plan['unlimited']);
        $this->assertSame(10, $plan['maxParticipants']);
        $this->assertSame(1440, $plan['maxMeetingMinutes']);
        $this->assertSame(0, $plan['largeRoomMinutes']);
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

    public function test_an_admins_webinar_holds_10_people_and_runs_up_to_a_day(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('meetings.store'), ['title' => 'Town hall', 'mode' => 'webinar'])
            ->assertSessionHasNoErrors()->assertRedirect(route('meetings.index'));

        $room = MeetRoom::where('usersId', $admin->id)->sole();
        $this->assertSame('webinar', $room->mode);
        $this->assertFalse(MeetRooms::canGrow($room));
        $this->assertSame(10, MeetRooms::maxPeople($room));
        $this->assertSame(1440, MeetSessions::lengthMinutes($room));
    }

    public function test_an_admins_rooms_past_10_people_use_credits_like_any_paid_account(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('meetings.store'), ['title' => 'Town hall', 'useCredits' => '1', 'maxPeople' => 30, 'duration' => 60])
            ->assertSessionHasErrors('useCredits');
        $this->assertSame(0, MeetRoom::count());

        $this->giveCredits($admin, 5);
        $room = $this->creditRoom($admin, maxPeople: 30, credits: 0);
        $this->spendLargeRoomMinutes($room, 120);
        $large = app(UsageMeter::class)->largeRoom($admin);
        $this->assertSame(120, $large['overage']);
        $this->assertSame(180, $large['creditLeft']);
    }

    public function test_the_dashboard_and_billing_page_say_there_are_no_limits(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('No limits')
            ->assertSee('24 hours');
        $this->actingAs($admin)->get(route('billing.index'))->assertOk()
            ->assertSee('Admin account')
            ->assertSee('Up to 10 people per meeting')
            ->assertSee('1 TB of storage')
            ->assertDontSee('AI transcripts');
    }
}
