<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSessions;
use App\Services\Usage\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * Admins have no plan limits for meetings of up to 10 people: they work with
 * the "Admin" plan (Plans::unlimited) whatever plan they hold, while their
 * real plan stays as it is for billing. An audience of more than 10 needs
 * webinar time, as for anyone. A suspended admin, and everyone else, keeps
 * their plan's limits.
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
        $this->assertSame(0, $plan['monthlyMinutes']);
        $this->assertFalse($plan['watermark']);
        $this->assertSame(1024 ** 4, $meter->storageCapBytes($admin));
        $this->assertNull($meter->meetingMinutes($admin)['cap']);
    }

    public function test_a_suspended_admin_and_everyone_else_keep_their_plans_limits(): void
    {
        $suspendedAdmin = User::factory()->admin()->suspended()->create();
        $member = User::factory()->create();

        foreach ([$suspendedAdmin, $member] as $user) {
            $this->assertSame('free', $user->currentPlan()['key']);
            $this->assertFalse($user->currentPlan()['unlimited']);
            $this->assertSame(600, $user->currentPlan()['monthlyMinutes']);
        }
        $this->assertSame('starter', User::factory()->onPlan('starter')->create()->currentPlan()['key']);
    }

    public function test_an_admins_webinar_needs_webinar_time_for_more_than_10_people(): void
    {
        $admin = User::factory()->admin()->create();
        $room = $this->webinarRoom($admin, minutes: 0);
        $this->assertSame(10, MeetRooms::maxPeople($room));
        $this->assertSame(480, MeetSessions::lengthMinutes($room));

        $this->giveWebinarTime($admin, 60);
        $this->assertSame(200, MeetRooms::maxPeople($room));
    }

    public function test_the_dashboard_and_billing_page_say_there_are_no_limits(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('No limits')
            ->assertSee('No time limit');
        $this->actingAs($admin)->get(route('billing.index'))->assertOk()
            ->assertSee('Admin account')
            ->assertSee('Up to 10 people')
            ->assertSee('1 TB of storage')
            ->assertDontSee('AI transcripts');
    }
}
