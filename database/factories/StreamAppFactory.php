<?php

namespace Database\Factories;

use App\Models\StreamApp;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StreamApp>
 */
class StreamAppFactory extends Factory
{
    /**
     * A Facebook app.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'platform' => 'facebook',
            'client_id' => fake()->numerify('###############'),
            'client_secret' => fake()->md5(),
        ];
    }

    public function youtube(): static
    {
        return $this->state(fn () => [
            'platform' => 'youtube',
            'client_id' => fake()->numerify('############').'-abc.apps.googleusercontent.com',
            'client_secret' => 'GOCSPX-'.fake()->md5(),
        ]);
    }
}
