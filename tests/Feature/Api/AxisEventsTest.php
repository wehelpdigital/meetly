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

    public function test_axis_can_set_a_plan_and_grant_hours(): void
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
            ->assertJsonPath('data.usage.largeRoomCapMinutes', config('plans.plans.pro.largeRoomMinutes'));
    }

    public function test_axis_can_add_and_take_away_credits(): void
    {
        $user = User::factory()->onPlan('starter')->create();

        $this->axisPost(self::URI, ['id' => 'evt_c1', 'type' => 'client.credits', 'data' => ['ref' => $user->axisRef(), 'credits' => 50, 'validDays' => 365, 'reason' => 'Webinar promo']])->assertOk();
        $this->axisPost(self::URI, ['id' => 'evt_c1', 'type' => 'client.credits', 'data' => ['ref' => $user->axisRef(), 'credits' => 50, 'validDays' => 365, 'reason' => 'Webinar promo']])->assertOk()->assertJson(['duplicate' => true]);

        $lot = HourCredit::firstOrFail();
        $this->assertSame(50 * 60, $lot->minutes);
        $this->assertSame('admin', $lot->source);
        $this->assertSame('Webinar promo', $lot->note);
        $this->assertTrue($lot->expires_at->isSameDay(now()->addDays(365)));

        $this->axisPost(self::URI, ['id' => 'evt_c2', 'type' => 'client.credits', 'data' => ['ref' => $user->axisRef(), 'credits' => -20, 'reason' => 'Refunded 20']])->assertOk();
        $this->assertSame(30 * 60, $lot->fresh()->minutes);

        $this->axisGet('/api/axis/v1/clients/'.$user->axisRef())
            ->assertOk()
            ->assertJsonPath('data.credits.left', 30)
            ->assertJsonPath('data.credits.lots.0.left', 30)
            ->assertJsonPath('data.credits.lots.0.source', 'admin')
            ->assertJsonPath('data.usage.creditMinutes', 30 * 60);
    }
}
