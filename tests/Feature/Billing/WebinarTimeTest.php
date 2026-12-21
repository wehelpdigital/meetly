<?php

namespace Tests\Feature\Billing;

use App\Support\WebinarTime;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What webinar time costs, and how many packs cover a webinar. */
class WebinarTimeTest extends TestCase
{
    public function test_two_hours_cost_150_pesos_and_last_a_year(): void
    {
        $this->assertSame('₱150 for 2 hours', WebinarTime::offer());
        $this->assertSame(120, WebinarTime::packMinutes());
        $this->assertSame(450.0, WebinarTime::priceFor(3));
        $this->assertSame('12 months', WebinarTime::validityLabel());
    }

    /** @return array<string, array{int, int}> */
    public static function shortfalls(): array
    {
        return ['nothing missing' => [0, 1], 'a minute' => [1, 1], 'exactly one pack' => [120, 1], 'a bit over' => [121, 2], 'more than one checkout takes' => [999999, 50]];
    }

    #[DataProvider('shortfalls')]
    public function test_the_packs_that_cover_what_is_missing(int $minutes, int $packs): void
    {
        $this->assertSame($packs, WebinarTime::packsFor($minutes));
    }

    public function test_ds_axis_prices_override_the_defaults(): void
    {
        Cache::put('meetly.mother.site', ['hourPack' => ['enabled' => true, 'hours' => 3, 'price' => 200, 'validDays' => 180, 'maxPacks' => 10, 'maxPeople' => 5000]], 600);

        $pricing = WebinarTime::pricing();

        $this->assertSame([3, 200.0, 180, 10], [$pricing['hours'], $pricing['price'], $pricing['validDays'], $pricing['maxPacks']]);
        $this->assertSame(200, $pricing['maxPeople'], 'How many people fit is Meetly’s own, not DS AXIS’s.');
        $this->assertSame('₱200 for 3 hours', WebinarTime::offer());
        $this->assertSame('180 days', WebinarTime::validityLabel());

        Cache::put('meetly.mother.site', ['hourPack' => ['enabled' => true, 'price' => 0]], 600);
        $this->assertFalse(WebinarTime::pricing()['enabled'], 'Without a price it is not for sale.');
    }
}
