<?php

namespace Database\Factories;

use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Team>
 */
class TeamFactory extends Factory
{
    /**
     * A team whose owner is on Starter with team accounts paid for a month.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'owner_id' => User::factory()->onPlan('starter')->state(fn () => ['team_ends_at' => now()->addMonth()]),
            'name' => fake()->company(),
        ];
    }
}
