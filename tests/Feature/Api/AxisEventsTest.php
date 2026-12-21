<?php

namespace Tests\Feature\Api;

use App\Models\HourCredit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

class AxisEventsTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    private const URI = '/api/axis/v1/events';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->linkAxis();
    }

    public function test_unsigned_and_badly_signed_calls_are_refused(): void
    {
        $this->postJson(self::URI, ['id' => 'e1', 'type' => 'client.status'])->assertUnauthorized();
        $this->axisPost(self::URI, ['id' => 'e1', 'type' => 'client.status'], 'wrong-secret')->assertUnauthorized();
        $this->axisPost(self::URI, ['id' => 'e1', 'type' => 'client.status'], null, time() - 3600)->assertUnauthorized();
    }

    public function test_calls_are_refused_when_meetly_is_not_linked(): void
    {
        config(['meetly.mother.token' => null]);

        $this->postJson(self::URI, ['id' => 'e1', 'type' => 'client.status'])->assertStatus(503);
    }

    public function test_a_paid_payment_event_starts_the_plan_and_repeats_are_ignored(): void
    {
        $user = User::factory()->create();
        $event = ['id' => 'evt_1', 'type' => 'payment.updated', 'data' => $this->axisPayment($user, ['status' => 'paid', 'paidAt' => now()->toIso8601String()])];

        $this->axisPost(self::URI, $event)->assertOk()->assertJson(['ok' => true]);
        $this->axisPost(self::URI, $event)->assertOk()->assertJson(['duplicate' => true]);

        $this->assertSame('starter', $user->fresh()->planKey());
        $this->assertSame(1, $user->subscriptions()->count());
    }

    public function test_axis_can_suspend_and_restore_a_client(): void
    {
        $user = User::factory()->create();

        $this->axisPost(self::URI, ['id' => 'evt_s', 'type' => 'client.status', 'data' => ['ref' => $user->axisRef(), 'status' => 'suspended', 'reason' => 'Chargeback']])->assertOk();
        $this->assertTrue($user->fresh()->isSuspended());

        $this->axisPost(self::URI, ['id' => 'evt_r', 'type' => 'client.status', 'data' => ['ref' => $user->axisRef(), 'status' => 'active']])->assertOk();
        $this->assertFalse($user->fresh()->isSuspended());
    }

    public function test_axis_can_set_a_plan_and_give_webinar_time(): void
    {
        $user = User::factory()->create();

        $this->axisPost(self::URI, ['id' => 'evt_p', 'type' => 'client.plan', 'data' => ['ref' => $user->axisRef(), 'plan' => 'business', 'endsAt' => now()->addMonths(3)->toIso8601String()]])->assertOk();
        $this->axisPost(self::URI, ['id' => 'evt_h', 'type' => 'client.hours', 'data' => ['ref' => $user->axisRef(), 'hours' => 20, 'validDays' => 30]])->assertOk();

        $this->assertSame('business', $user->fresh()->planKey());
        $this->assertSame(1200, HourCredit::firstOrFail()->minutes);
    }

    public function test_an_unknown_client_is_a_404_and_unknown_events_are_ignored(): void
    {
        $this->axisPost(self::URI, ['id' => 'evt_x', 'type' => 'client.status', 'data' => ['ref' => 'u_424242', 'status' => 'suspended']])->assertNotFound();
        $this->axisPost(self::URI, ['id' => 'evt_y', 'type' => 'something.new', 'data' => []])->assertOk()->assertJson(['ignored' => true]);
    }

    public function test_axis_can_read_health_and_a_client(): void
    {
        $user = User::factory()->onPlan('pro')->create();

        $this->axisGet('/api/axis/v1/health')->assertOk()->assertJsonPath('data.app', 'meetly');
        $this->axisGet('/api/axis/v1/clients/'.$user->axisRef())
            ->assertOk()
            ->assertJsonPath('data.plan', 'pro')
            ->assertJsonPath('data.usage.meetingCapMinutes', 0);
        $this->axisGet('/api/axis/v1/clients/'.User::factory()->create()->axisRef())->assertOk()->assertJsonPath('data.usage.meetingCapMinutes', 600);
    }

    public function test_webinar_time_is_given_once_per_event_and_taken_away_in_half_hours(): void
    {
        $user = User::factory()->create();
        $give = ['id' => 'evt_c1', 'type' => 'client.hours', 'data' => ['ref' => $user->axisRef(), 'hours' => 4, 'validDays' => 90, 'reason' => 'Webinar promo']];

        $this->axisPost(self::URI, $give)->assertOk();
        $this->axisPost(self::URI, $give)->assertOk()->assertJson(['duplicate' => true]);

        $lot = HourCredit::sole();
        $this->assertSame([240, 'admin', 'Webinar promo'], [$lot->minutes, $lot->source, $lot->note]);
        $this->assertTrue($lot->expires_at->isSameDay(now()->addDays(90)));

        $this->axisPost(self::URI, ['id' => 'evt_c2', 'type' => 'client.hours', 'data' => ['ref' => $user->axisRef(), 'hours' => -1.5, 'reason' => 'Refunded']])->assertOk();

        $this->axisGet('/api/axis/v1/clients/'.$user->axisRef())
            ->assertOk()
            ->assertJsonPath('data.webinarTime.minutesLeft', 150)
            ->assertJsonPath('data.webinarTime.lots.0.left', 150)
            ->assertJsonPath('data.webinarTime.lots.0.source', 'admin');
    }

    public function test_credits_from_an_event_still_on_its_way_become_webinar_time(): void
    {
        $user = User::factory()->create();

        $this->axisPost(self::URI, ['id' => 'evt_c3', 'type' => 'client.credits', 'data' => ['ref' => $user->axisRef(), 'credits' => 50, 'validDays' => 365, 'reason' => 'Webinar promo']])->assertOk();

        $this->assertSame(400, HourCredit::sole()->minutes);
    }
}
