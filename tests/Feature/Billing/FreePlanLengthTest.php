<?php

namespace Tests\Feature\Billing;

use App\Services\Meet\MeetSessions;
use App\Support\Plans;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Free meetings last 1 hour 30 minutes, and every page says so in hours and
 * minutes rather than "90 min".
 */
class FreePlanLengthTest extends TestCase
{
    use RefreshDatabase;

    public function test_free_meetings_last_an_hour_and_a_half(): void
    {
        $this->assertSame(90, Plans::get('free')['maxMeetingMinutes']);
    }

    public function test_lengths_read_in_hours_and_minutes(): void
    {
        $this->assertSame(['45 min', '1 hour', '1 hr 30 min', '4 hours', '2 hr 15 min'],
            array_map(Plans::minutesLabel(...), [45, 60, 90, 240, 135]));
        $this->assertSame(['1 minute', '45 minutes', '1 hour', '1 hour 30 minutes', '2 hours 1 minute'],
            array_map(MeetSessions::duration(...), [1, 45, 60, 90, 121]));
    }

    public function test_the_pricing_page_shows_the_free_length(): void
    {
        $this->get(route('pricing'))->assertOk()->assertSee('1 hr 30 min')->assertDontSee('90 min');
    }
}
