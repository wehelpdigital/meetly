<?php

namespace Database\Factories;

use App\Models\CalendarLink;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CalendarLink>
 */
class CalendarLinkFactory extends Factory
{
    /**
     * A Google Calendar connected with both permissions, its access token good for an hour.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => 'google',
            'client_id' => 'google-client-id',
            'account_email' => fake()->safeEmail(),
            'access_token' => 'ya29.access',
            'refresh_token' => '1//refresh',
            'token_expires_at' => now()->addHour(),
            'can_add_events' => true,
            'check_busy' => true,
            'add_events' => true,
        ];
    }

    /** Google gave only the free/busy permission. */
    public function busyOnly(): static
    {
        return $this->state(fn () => ['can_add_events' => false]);
    }
}
