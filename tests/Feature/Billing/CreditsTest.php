<?php

namespace Tests\Feature\Billing;

use App\Support\Credits;
use App\Support\Plans;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CreditsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['meetly.mother.url' => null, 'meetly.mother.token' => null]);
        Plans::forget();
    }

    public function test_bigger_purchases_cost_less_per_credit(): void
    {
        $this->assertSame(10.0, Credits::unitPrice(20));
        $this->assertSame(10.0, Credits::unitPrice(199));
        $this->assertSame(9.0, Credits::unitPrice(200));
        $this->assertSame(8.0, Credits::unitPrice(1000));

        $this->assertSame(200.0, Credits::priceFor(20));
        $this->assertSame(1990.0, Credits::priceFor(199));
        $this->assertSame(1800.0, Credits::priceFor(200));
        $this->assertSame(8000.0, Credits::priceFor(1000));
    }

    public function test_an_estimate_is_people_times_hours_and_nothing_within_the_free_size(): void
    {
        $this->assertSame(0, Credits::estimate(10, 120));
        $this->assertSame(22, Credits::estimate(11, 120));
        $this->assertSame(50, Credits::estimate(100, 30));
        $this->assertSame(8, Credits::estimate(15, 30), '7.5 credits round up to 8.');
    }

    public function test_a_webinars_estimate_is_one_credit_for_ten_viewers_an_hour(): void
    {
        $this->assertSame(0, Credits::estimate(10, 120, webinar: true));
        $this->assertSame(20, Credits::estimate(200, 60, webinar: true));
        $this->assertSame(2, Credits::estimate(11, 60, webinar: true), '1.1 credits round up to 2.');
    }

    public function test_a_viewers_tenth_adds_up_however_often_they_are_counted(): void
    {
        $paid = 0;
        for ($seen = 0; $seen < 3600; $seen += 33) {
            $paid += Credits::viewerSeconds($seen, min(33, 3600 - $seen));
        }

        $this->assertSame(360, $paid);
    }

    public function test_minutes_and_credits_convert_and_label_with_one_decimal(): void
    {
        $this->assertSame(12.5, Credits::fromMinutes(750));
        $this->assertSame(12.4, Credits::fromMinutes(749), 'A balance is never shown higher than it is.');
        $this->assertSame(90, Credits::toMinutes(1.5));
        $this->assertSame('1 credit', Credits::label(1));
        $this->assertSame('12.5 credits', Credits::label(12.5));
        $this->assertSame('1,200 credits', Credits::label(1200));
    }

    public function test_the_tier_table_starts_at_the_minimum_purchase(): void
    {
        $this->assertSame([
            ['from' => 20, 'to' => 199, 'price' => 10.0],
            ['from' => 200, 'to' => 999, 'price' => 9.0],
            ['from' => 1000, 'to' => null, 'price' => 8.0],
        ], Credits::tierTable());
        $this->assertSame(20, Credits::clamp(3));
        $this->assertSame(10000, Credits::clamp(50000));
        $this->assertSame('12 months', Credits::validityLabel());
    }

    public function test_ds_axis_prices_override_the_defaults(): void
    {
        Cache::put('meetly.mother.site', ['credits' => [
            'enabled' => true, 'price' => 12, 'tiers' => [['from' => 500, 'price' => 10], ['from' => 0, 'price' => 1]],
            'min' => 50, 'max' => 2000, 'validDays' => 180, 'freePeople' => 50,
        ]], 600);

        $pricing = Credits::pricing();

        $this->assertSame(12.0, $pricing['price']);
        $this->assertSame([['from' => 500, 'price' => 10.0]], $pricing['tiers'], 'Broken tiers are dropped.');
        $this->assertSame(50, $pricing['min']);
        $this->assertSame(180, $pricing['validDays']);
        $this->assertSame(10, $pricing['freePeople'], 'The free size is Meetly\'s own, not DS AXIS\'s.');
        $this->assertSame(600.0, Credits::priceFor(50));
        $this->assertSame('180 days', Credits::validityLabel());
    }
}
