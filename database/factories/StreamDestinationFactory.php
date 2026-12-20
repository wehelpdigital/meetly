<?php

namespace Database\Factories;

use App\Models\StreamDestination;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StreamDestination>
 */
class StreamDestinationFactory extends Factory
{
    /**
     * A platform with a server address and stream key.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'platform' => 'custom',
            'kind' => 'key',
            'name' => ucfirst(fake()->word()),
            'server_url' => 'rtmps://live.example.com/app',
            'stream_key' => fake()->uuid(),
        ];
    }

    public function facebookPage(): static
    {
        return $this->account('facebook', fake()->numerify('1##############'));
    }

    public function youtubeChannel(): static
    {
        return $this->account('youtube', 'UC'.fake()->lexify('??????????????????????'))->state(fn () => [
            'refresh_token' => 'refresh-'.fake()->uuid(),
            'token_expires_at' => now()->addHour(),
        ]);
    }

    public function tiktok(): static
    {
        return $this->state(fn () => ['platform' => 'tiktok', 'name' => 'TikTok', 'server_url' => null, 'stream_key' => null]);
    }

    private function account(string $platform, string $externalId): static
    {
        return $this->state(fn () => [
            'platform' => $platform,
            'kind' => 'account',
            'external_id' => $externalId,
            'access_token' => 'access-'.fake()->uuid(),
            'server_url' => null,
            'stream_key' => null,
        ]);
    }
}
