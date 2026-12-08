<?php

namespace Tests\Feature\Billing;

use App\Models\HourCredit;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use App\Services\Usage\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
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

    public function test_paid_credits_become_one_lot_once(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $data = $this->axisPayment($user, [
            'status' => 'paid', 'item' => ['type' => 'credits', 'credits' => 120], 'title' => 'Meetly credits × 120',
            'amount' => 1200, 'paidAt' => now()->toIso8601String(),
        ]);

        $payment = $this->subscriptions->sync($user, $data);
        $this->subscriptions->sync($user, $data);
        $this->subscriptions->apply($payment);

        $this->assertSame('credits', $payment->item_type);
        $this->assertSame(120, $payment->credits);
        $this->assertNotNull($payment->applied_at);
        $this->assertSame(1, HourCredit::count());
        $lot = HourCredit::firstOrFail();
        $this->assertSame(120 * 60, $lot->minutes);
        $this->assertSame('payment', $lot->source);
        $this->assertSame($data['token'], $lot->payment_token);
        $this->assertTrue($lot->expires_at->equalTo(now()->addDays(config('plans.credits.validDays'))));
        $this->assertSame(120.0, app(UsageMeter::class)->creditsLeft($user->fresh()));
    }

    public function test_support_can_add_credits_and_take_unused_ones_away_oldest_expiring_first(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $this->subscriptions->grantCredits($user, 10, 365, 'Sorry for the outage');
        $this->subscriptions->grantCredits($user, 5, 30, null);

        $soon = HourCredit::query()->orderBy('expires_at')->firstOrFail();
        $this->assertSame('admin', $soon->source);
        $this->assertSame('Added by Meetly support', $soon->note);
        $this->assertSame(15.0, app(UsageMeter::class)->creditsLeft($user));

        $taken = $this->subscriptions->grantCredits($user, -7, 365, 'Granted by mistake');

        $this->assertSame(-7.0, $taken);
        $this->assertSame(0, $soon->fresh()->minutes, 'The lot expiring first is emptied first.');
        $this->assertSame(8 * 60, HourCredit::query()->orderByDesc('expires_at')->firstOrFail()->minutes);
        $this->assertSame(8.0, app(UsageMeter::class)->creditsLeft($user));

        $this->assertSame(-8.0, $this->subscriptions->grantCredits($user, -50, 365, 'Close account'), 'Never more than what is left.');
        $this->assertSame(0.0, app(UsageMeter::class)->creditsLeft($user));
    }

    public function test_taking_credits_away_never_touches_minutes_already_used_this_cycle(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $this->subscriptions->grantCredits($user, 10, 365, 'Welcome');
        $room = MeetRoom::create(['usersId' => $user->id, 'code' => 'abcdefghij', 'title' => 'Big class', 'engine' => 'livekit']);
        DB::table('meet_participants')->insert([
            'roomId' => $room->id, 'engine' => 'livekit', 'peerId' => (string) Str::uuid(), 'secretHash' => str_repeat('0', 64),
            'name' => 'Guest', 'status' => 'left', 'joinedAt' => now(), 'seconds' => 3 * 3600, 'livekitSeconds' => 3 * 3600,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(-7.0, $this->subscriptions->grantCredits($user, -10, 365, 'Refunded'));
        $this->assertSame(0.0, app(UsageMeter::class)->creditsLeft($user));
        $this->assertSame(3 * 60, HourCredit::firstOrFail()->minutes);
    }

    public function test_a_pending_payment_gives_nothing(): void
    {
        $user = User::factory()->create();

        $this->subscriptions->sync($user, $this->axisPayment($user));

        $this->assertSame('free', $user->fresh()->planKey());
    }
}
