<?php

namespace Database\Factories;

use App\Models\CrmContact;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CrmContact>
 */
class CrmContactFactory extends Factory
{
    /**
     * A contact who came from a meeting's join form.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'email' => fake()->unique()->safeEmail(),
            'name' => fake()->name(),
            'phone' => null,
            'fields' => null,
            'source' => 'form',
            'first_seen_at' => now()->subDays(3),
            'last_seen_at' => now()->subDay(),
        ];
    }
}
