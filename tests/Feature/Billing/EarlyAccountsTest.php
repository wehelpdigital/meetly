<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Free accounts from before the December 2026 price list keep the old limits
 * until January 5, 2027, and their pages say what changes.
 */
class EarlyAccountsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['plans.early_accounts' => ['before' => '2026-12-22', 'until' => '2027-01-05', 'maxParticipants' => 3, 'monthlyMinutes' => 0]]);
        $this->travelTo(Carbon::parse('2026-12-28 10:00', 'Asia/Manila'));
    }

    public function test_an_account_from_before_keeps_the_old_limits_until_the_day(): void
    {
        $user = $this->accountFrom('2026-12-21 23:59');

        $this->assertSame([3, 0], [$user->currentPlan()['maxParticipants'], $user->currentPlan()['monthlyMinutes']]);
        $this->actingAs($user)->get(route('meetings.index'))->assertOk()
            ->assertSee('The Free plan changes on January 5, 2027:')
            ->assertSee('1-on-1 meetings, 600 minutes a month');

        $this->travelTo(Carbon::parse('2027-01-05 00:01', 'Asia/Manila'));
        $this->assertSame([2, 600], [$user->currentPlan()['maxParticipants'], $user->currentPlan()['monthlyMinutes']]);
        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertDontSee('data-plan-change', false);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function othersWithoutANotice(): array
    {
        return [
            'a new account' => [['created_at' => '2026-12-22 08:00']],
            'a paying one' => [['created_at' => '2026-12-01 08:00', 'plan' => 'starter', 'plan_started_at' => '2026-12-01 08:00', 'plan_ends_at' => '2027-06-01 08:00']],
        ];
    }

    /** @param array<string, mixed> $attributes */
    #[DataProvider('othersWithoutANotice')]
    public function test_others_are_on_the_new_plans_at_once(array $attributes): void
    {
        $user = User::factory()->create($attributes);

        $this->assertSame($user->planKey() === 'free' ? 2 : 10, $user->currentPlan()['maxParticipants']);
        foreach (['dashboard', 'meetings.index', 'billing.index'] as $page) {
            $this->actingAs($user)->get(route($page))->assertOk()->assertDontSee('data-plan-change', false);
        }
    }

    private function accountFrom(string $manila): User
    {
        return User::factory()->create(['created_at' => Carbon::parse($manila, 'Asia/Manila')->timezone(config('app.timezone'))]);
    }
}
