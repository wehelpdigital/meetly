<?php

namespace Tests\Feature\Billing;

use App\Models\HourCredit;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

class SubscriptionsTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    private Subscriptions $subscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->subscriptions = app(Subscriptions::class);
        $this->freezeSecond();
    }

    public function test_a_first_plan_starts_today_for_a_month(): void
    {
        $user = User::factory()->create();

        $this->subscriptions->extendPlan($user, 'starter', 1, 'payment');

        $this->assertSame('starter', $user->fresh()->planKey());
        $this->assertTrue($user->fresh()->plan_ends_at->equalTo(now()->addMonthNoOverflow()));
    }

    public function test_renewing_the_same_plan_adds_to_the_end_date(): void
    {
        $user = User::factory()->onPlan('starter', 10)->create();
        $end = $user->plan_ends_at->copy();

        $this->subscriptions->extendPlan($user, 'starter', 12, 'payment');

        $this->assertTrue($user->fresh()->plan_ends_at->equalTo($end->addMonthsNoOverflow(12)));
    }

    public function test_switching_plans_credits_the_unused_days_pro_rata(): void
    {
        // 15 days of Starter (₱200/mo) left are worth 15 × 200/30 = ₱100 → 100 / (999/30) = 3 extra days of Pro.
        $user = User::factory()->onPlan('starter', 15)->create();

        $this->subscriptions->extendPlan($user, 'pro', 1, 'payment');

        $fresh = $user->fresh();
        $this->assertSame('pro', $fresh->planKey());
        $expectedExtra = (int) floor((15 * (config('plans.plans.starter.price') / 30)) / (config('plans.plans.pro.price') / 30));
        $this->assertTrue($fresh->plan_ends_at->equalTo(now()->addMonthNoOverflow()->addDays($expectedExtra)));
    }

    public function test_a_paid_hour_pack_becomes_a_credit_once(): void
    {
        $user = User::factory()->onPlan('pro')->create();
        $data = $this->axisPayment($user, ['status' => 'paid', 'item' => ['type' => 'hours', 'packs' => 1, 'hours' => 50], 'paidAt' => now()->toIso8601String()]);

        $this->subscriptions->sync($user, $data);
        $this->subscriptions->sync($user, $data);

        $this->assertSame(1, HourCredit::count());
        $credit = HourCredit::firstOrFail();
        $this->assertSame(3000, $credit->minutes);
        $this->assertTrue($credit->expires_at->equalTo(now()->addDays(config('plans.hour_pack.validDays'))));
    }

    public function test_a_pending_payment_gives_nothing(): void
    {
        $user = User::factory()->create();

        $this->subscriptions->sync($user, $this->axisPayment($user));

        $this->assertSame('free', $user->fresh()->planKey());
    }
}
