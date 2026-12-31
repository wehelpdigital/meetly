<?php

namespace Tests\Feature\Billing;

use App\Models\StorageBoost;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Ai\AiCredits;
use App\Services\Billing\Subscriptions;
use App\Services\Usage\StorageBoosts;
use App\Services\Usage\WebinarMinutes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

/**
 * A payment DS AXIS marks refunded takes back what it gave, so the account is as it would otherwise be: a plan's time
 * (or the plan it replaced comes back), unused webinar time and AI credits, and the storage pack. Team accounts are in
 * Tests\Feature\Teams\TeamAccountsTest.
 */
class RefundsTest extends TestCase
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

    /**
     * A payment DS AXIS says is paid, given to the user.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed> what DS AXIS said, to refund it later
     */
    private function pay(User $user, string $letter, array $item): array
    {
        $data = $this->axisPayment($user, ['token' => 'tok'.str_repeat($letter, 29), 'status' => 'paid', 'paidAt' => now()->toIso8601String(),
            'item' => $item, 'title' => 'LemonJuice '.$item['type']]);
        $this->subscriptions->sync($user, $data);

        return $data;
    }

    /** @param  array<string, mixed>  $paid */
    private function refund(User $user, array $paid): void
    {
        $this->subscriptions->sync($user, ['status' => 'refunded'] + $paid);
    }

    public function test_a_refunded_first_plan_goes_back_to_free(): void
    {
        $user = User::factory()->create();
        $starter = $this->pay($user, 'A', ['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        $this->travel(3)->days();

        $this->refund($user, $starter);

        $user->refresh();
        $this->assertSame(['free', null, null], [$user->plan, $user->plan_ends_at, $user->plan_started_at]);
        $this->assertSame(['payment', 'refund'], Subscription::orderBy('id')->pluck('source')->all());
        $this->assertSame('Refunded: LemonJuice plan', Subscription::where('source', 'refund')->value('note'));
    }

    public function test_a_refunded_renewal_takes_off_only_its_months(): void
    {
        $user = User::factory()->create();
        $this->pay($user, 'A', ['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        $endsAfterFirst = $user->fresh()->plan_ends_at->copy();
        $renewal = $this->pay($user, 'B', ['type' => 'plan', 'plan' => 'starter', 'months' => 12]);
        $this->travel(2)->days();

        $this->refund($user, $renewal);

        $this->assertSame('starter', $user->fresh()->planKey());
        $this->assertTrue($user->fresh()->plan_ends_at->equalTo($endsAfterFirst));
    }

    public function test_a_refunded_switch_goes_back_to_the_plan_it_replaced(): void
    {
        $user = User::factory()->create();
        $this->pay($user, 'A', ['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        [$starterStarted, $starterEnds] = [$user->fresh()->plan_started_at->copy(), $user->fresh()->plan_ends_at->copy()];
        $this->travel(10)->days();
        $pro = $this->pay($user, 'B', ['type' => 'plan', 'plan' => 'pro', 'months' => 1]);
        $this->assertSame('pro', $user->fresh()->planKey());
        $this->travel(2)->days();

        $this->refund($user, $pro);

        $user->refresh();
        $this->assertSame('starter', $user->planKey());
        $this->assertTrue($user->plan_ends_at->equalTo($starterEnds));
        $this->assertTrue($user->plan_started_at->equalTo($starterStarted));
    }

    public function test_after_a_switch_more_of_the_new_plan_keeps_what_the_old_one_was_worth(): void
    {
        $user = User::factory()->create();
        $this->pay($user, 'A', ['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        $this->travel(10)->days();
        $switch = $this->pay($user, 'B', ['type' => 'plan', 'plan' => 'pro', 'months' => 1]);
        $this->pay($user, 'C', ['type' => 'plan', 'plan' => 'pro', 'months' => 1]);
        $ends = $user->fresh()->plan_ends_at->copy();

        $this->refund($user, $switch);

        $this->assertSame('pro', $user->fresh()->planKey());
        $this->assertTrue($user->fresh()->plan_ends_at->equalTo($ends->subSeconds((int) now()->diffInSeconds(now()->addMonthNoOverflow()))));
    }

    public function test_refunding_a_plan_switched_away_from_takes_off_what_it_was_worth(): void
    {
        $user = User::factory()->create();
        $starter = $this->pay($user, 'A', ['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        $this->travel(10)->days();
        $this->pay($user, 'B', ['type' => 'plan', 'plan' => 'pro', 'months' => 1]);
        $this->assertTrue($user->fresh()->plan_ends_at->gt(now()->addMonthNoOverflow()->addDay()));   // Starter's days, as Pro

        $this->refund($user, $starter);

        $this->assertSame('pro', $user->fresh()->planKey());
        $this->assertEqualsWithDelta(now()->addMonthNoOverflow()->timestamp, $user->fresh()->plan_ends_at->timestamp, 86400);
    }

    public function test_refunded_webinar_time_and_ai_credits_take_back_only_what_is_unused(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        WebinarMinutes::add($user, 60, 60, 'admin', 'A gift');
        app(AiCredits::class)->add($user, 20, 400, 'admin', 'A gift');
        $hours = $this->pay($user, 'A', ['type' => 'hours', 'hours' => 2, 'packs' => 1, 'validDays' => 30]);
        $credits = $this->pay($user, 'B', ['type' => 'ai', 'credits' => 100, 'packs' => 1, 'validDays' => 365]);
        WebinarMinutes::spend($user, 30);
        app(AiCredits::class)->take($user, 10);
        $this->assertSame([150, 110], [WebinarMinutes::left($user), app(AiCredits::class)->bought($user)]);

        $this->refund($user, $hours);
        $this->refund($user, $credits);

        $this->assertSame([60, 20], [WebinarMinutes::left($user), app(AiCredits::class)->bought($user)]);   // the gifts stay
    }

    public function test_a_refunded_storage_pack_ends_now_and_the_next_one_moves_up(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $first = $this->pay($user, 'A', ['type' => 'storage', 'pack' => '5gb', 'mb' => 5120, 'validDays' => 30]);
        $this->pay($user, 'B', ['type' => 'storage', 'pack' => '5gb', 'mb' => 5120, 'validDays' => 30]);
        $this->travel(5)->days();

        $this->refund($user, $first);

        [$refunded, $next] = StorageBoost::orderBy('id')->get()->all();
        $this->assertTrue($refunded->expires_at->equalTo(now()));
        $this->assertTrue($next->starts_at->equalTo(now()));
        $this->assertTrue($next->expires_at->equalTo(now()->addDays(30)));
        $this->assertSame(5120, StorageBoosts::activeMb($user));
    }

    public function test_a_storage_pack_refunded_before_it_starts_never_runs(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $this->pay($user, 'A', ['type' => 'storage', 'pack' => '5gb', 'mb' => 5120, 'validDays' => 30]);
        $later = $this->pay($user, 'B', ['type' => 'storage', 'pack' => '5gb', 'mb' => 5120, 'validDays' => 30]);

        $this->refund($user, $later);

        $this->assertCount(1, StorageBoosts::running($user));
        $this->assertSame(5120, StorageBoosts::activeMb($user));
    }
}
