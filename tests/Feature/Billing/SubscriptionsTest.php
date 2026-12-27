<?php

namespace Tests\Feature\Billing;

use App\Models\HourCredit;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use App\Services\Usage\WebinarMinutes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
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
        // 15 days of Starter (₱199 a month) left are worth half a month of it, as days of Pro.
        $user = User::factory()->onPlan('starter', 15)->create();

        $this->subscriptions->extendPlan($user, 'pro', 1, 'payment');

        $fresh = $user->fresh();
        $this->assertSame('pro', $fresh->planKey());
        $expectedExtra = (int) floor((15 * (config('plans.plans.starter.price') / 30)) / (config('plans.plans.pro.price') / 30));
        $this->assertTrue($fresh->plan_ends_at->equalTo(now()->addMonthNoOverflow()->addDays($expectedExtra)));
    }

    /** @return array<string, array{array<string, mixed>, int, int}> */
    public static function paidTime(): array
    {
        return [
            'webinar time' => [['type' => 'hours', 'packs' => 2, 'hours' => 4, 'validDays' => 365], 240, 365],
            'without the details' => [['type' => 'hours', 'packs' => 2], 240, 365],
            'credits bought before they were retired' => [['type' => 'credits', 'credits' => 120], 960, 365],
        ];
    }

    /** @param array<string, mixed> $item */
    #[DataProvider('paidTime')]
    public function test_paid_webinar_time_becomes_one_lot_once(array $item, int $minutes, int $days): void
    {
        $user = User::factory()->create();
        $data = $this->axisPayment($user, ['status' => 'paid', 'item' => $item, 'title' => 'Meetly webinar time', 'amount' => 300, 'paidAt' => now()->toIso8601String()]);

        $payment = $this->subscriptions->sync($user, $data);
        $this->subscriptions->sync($user, $data);
        $this->subscriptions->apply($payment);

        $this->assertNotNull($payment->applied_at);
        $lot = HourCredit::sole();
        $this->assertSame([$minutes, 'payment', $data['token']], [$lot->minutes, $lot->source, $lot->payment_token]);
        $this->assertTrue($lot->expires_at->equalTo(now()->addDays($days)));
        $this->assertSame($minutes, WebinarMinutes::left($user));
    }

    public function test_support_adds_hours_and_takes_unused_ones_away(): void
    {
        $user = User::factory()->create();
        $this->assertSame(90, $this->subscriptions->grantHours($user, 1.5, 30, null));

        $lot = HourCredit::sole();
        $this->assertSame(['admin', 'Added by LemonJuice support'], [$lot->source, $lot->note]);
        $this->assertTrue($lot->expires_at->equalTo(now()->addDays(30)));

        $this->assertSame(-30, $this->subscriptions->grantHours($user, -0.5, 365, 'Granted by mistake'));
        $this->assertSame(-60, $this->subscriptions->grantHours($user, -10, 365, 'Close account'), 'Never more than what is left.');
        $this->assertSame(0, WebinarMinutes::left($user));
    }

    public function test_a_pending_payment_gives_nothing(): void
    {
        $user = User::factory()->create();

        $this->subscriptions->sync($user, $this->axisPayment($user));

        $this->assertSame('free', $user->fresh()->planKey());
    }
}
