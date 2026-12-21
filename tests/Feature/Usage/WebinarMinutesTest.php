<?php

namespace Tests\Feature\Usage;

use App\Models\HourCredit;
use App\Models\User;
use App\Services\Usage\WebinarMinutes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The balance of webinar time: lots with their own end date, spent and taken
 * away from the one that ends first, added once per payment.
 */
class WebinarMinutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_lot_that_ends_first_is_used_first_and_ended_ones_do_not_count(): void
    {
        $user = User::factory()->create();
        $late = $this->lot($user, 120, 300);
        $soon = $this->lot($user, 30, 10);
        $ended = $this->lot($user, 500, -1);
        $this->lot(User::factory()->create(), 999, 300);
        $this->assertSame(150, WebinarMinutes::left($user));

        $this->assertSame(45, WebinarMinutes::spend($user, 45));

        $this->assertSame([30, 15, 0], [$soon->fresh()->used_minutes, $late->fresh()->used_minutes, $ended->fresh()->used_minutes]);
        $this->assertSame(105, WebinarMinutes::left($user));
        $this->assertSame(105, WebinarMinutes::leftCached($user), 'Spending refreshes the balance a running webinar reads.');
    }

    public function test_no_more_is_spent_than_there_is(): void
    {
        $user = User::factory()->create();
        $this->lot($user, 5, 10);

        $this->assertSame(5, WebinarMinutes::spend($user, 8));
        $this->assertSame(0, WebinarMinutes::left($user));
        $this->assertSame(0, WebinarMinutes::spend($user, 1));
    }

    public function test_a_payment_adds_its_time_once(): void
    {
        $user = User::factory()->create();

        WebinarMinutes::add($user, 120, 365, 'payment', 'Meetly webinar time', 'tok1');
        WebinarMinutes::add($user, 120, 365, 'payment', 'Meetly webinar time', 'tok1');
        WebinarMinutes::add($user, 30, 30, 'admin', 'Sorry for the trouble');

        $this->assertSame(150, WebinarMinutes::left($user));
        $this->assertSame(2, HourCredit::count());
    }

    public function test_support_takes_only_unused_time_away(): void
    {
        $user = User::factory()->create();
        $lot = $this->lot($user, 120, 100, used: 90);

        $this->assertSame(30, WebinarMinutes::remove($user, 600));
        $this->assertSame([90, 90], [$lot->fresh()->minutes, $lot->fresh()->used_minutes]);
        $this->assertSame(0, WebinarMinutes::left($user));
    }

    public function test_anyone_may_buy_it_also_on_free_unless_their_account_is_on_hold(): void
    {
        $this->assertTrue(WebinarMinutes::canBuy(User::factory()->create()));
        $this->assertTrue(WebinarMinutes::canBuy(User::factory()->onPlan('starter')->create()));
        $this->assertFalse(WebinarMinutes::canBuy(User::factory()->suspended()->create()));

        config(['plans.webinar.enabled' => false]);
        $this->assertFalse(WebinarMinutes::canBuy(User::factory()->create()));
    }

    private function lot(User $user, int $minutes, int $days, int $used = 0): HourCredit
    {
        return HourCredit::create(['user_id' => $user->id, 'minutes' => $minutes, 'used_minutes' => $used, 'expires_at' => now()->addDays($days), 'source' => 'payment', 'note' => 'Webinar time']);
    }
}
