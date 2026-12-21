<?php

namespace Database\Factories;

use App\Models\CloudApp;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CloudApp>
 */
class CloudAppFactory extends Factory
{
    /**
     * Meetly's Google project.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'provider' => 'google',
            'client_id' => fake()->numerify('############').'-meetly.apps.googleusercontent.com',
            'client_secret' => 'GOCSPX-'.fake()->md5(),
        ];
    }

    public function dropbox(): static
    {
        return $this->state(fn () => [
            'provider' => 'dropbox',
            'client_id' => fake()->regexify('[a-z0-9]{15}'),
            'client_secret' => fake()->regexify('[a-z0-9]{15}'),
        ]);
    }
}
