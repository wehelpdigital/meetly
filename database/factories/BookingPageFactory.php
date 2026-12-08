<?php

namespace Database\Factories;

use App\Models\BookingPage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BookingPage>
 */
class BookingPageFactory extends Factory
{
    /**
     * A 30-minute page on a Starter account: weekdays 9 AM–5 PM Philippine time, no buffer or notice.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'usersId' => User::factory()->onPlan('starter'),
            'slug' => 'call-'.Str::lower(Str::random(8)),
            'title' => 'Discovery call',
            'description' => null,
            'durationMinutes' => 30,
            'timezone' => 'Asia/Manila',
            'availability' => BookingPage::defaultAvailability(),
            'bufferMinutes' => 0,
            'minNoticeMinutes' => 0,
            'maxDaysAhead' => 30,
            'reminders' => ['offsets' => [1440, 60]],
            'questions' => ['phone' => 'off', 'fields' => []],
            'isActive' => true,
            'delete_status' => 'active',
        ];
    }

    /** Every day open between two times. */
    public function openDaily(string $start = '09:00', string $end = '17:00'): static
    {
        return $this->state(fn () => ['availability' => array_map(fn () => ['on' => true, 'ranges' => [[$start, $end]]], BookingPage::defaultAvailability())]);
    }
}
