<?php

namespace Tests\Feature\Billing;

use App\Services\Meet\MeetSessions;
use App\Support\Plans;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What the two plans hold, in the words every page uses.
 */
class PlanLimitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_free_is_one_on_one_for_600_minutes_and_starter_ten_people_without_a_limit(): void
    {
        $words = fn (string $key) => [Plans::peopleLabel(Plans::get($key)['maxParticipants']), Plans::monthlyLabel(Plans::get($key)['monthlyMinutes']), Plans::meetingLengthLabel(Plans::get($key)['maxMeetingMinutes'])];

        $this->assertSame(['1-on-1 meetings', '600 minutes a month', 'No time limit'], $words('free'));
        $this->assertSame(['Up to 10 people', 'Unlimited meetings', 'No time limit'], $words('starter'));
        $this->assertSame([199.0, 1990.0], [Plans::get('starter')['price'], Plans::get('starter')['yearlyPrice']]);
    }

    public function test_lengths_read_in_hours_and_minutes(): void
    {
        $this->assertSame(['45 min', '1 hour', '1 hr 30 min', '4 hours', '2 hr 15 min'],
            array_map(Plans::minutesLabel(...), [45, 60, 90, 240, 135]));
        $this->assertSame(['1 minute', '45 minutes', '1 hour', '1 hour 30 minutes', '2 hours 1 minute'],
            array_map(MeetSessions::duration(...), [1, 45, 60, 90, 121]));
    }
}
