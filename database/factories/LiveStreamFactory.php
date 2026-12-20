<?php

namespace Database\Factories;

use App\Models\LiveStream;
use App\Models\StreamDestination;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LiveStream>
 */
class LiveStreamFactory extends Factory
{
    /**
     * A live video the app is sending now, to no platform yet (to()).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'room_id' => 1,
            'title' => fake()->sentence(3),
            'privacy' => 'public',
            'status' => 'live',
            'targets' => [],
            'started_at' => now(),
            'seen_at' => now(),
        ];
    }

    /** Sent to these places, all live. */
    public function to(StreamDestination ...$destinations): static
    {
        return $this->state(fn () => ['targets' => array_map(fn (StreamDestination $d) => [
            'id' => 'd'.$d->id,
            'destinationId' => $d->id,
            'platform' => $d->platform,
            'name' => $d->name,
            'server' => 'rtmps://live.example.com/app',
            'key' => 'the-stream-key',
            'broadcastId' => $d->isAccount() ? 'video-'.$d->id : null,
            'watchUrl' => null,
            'status' => 'live',
            'error' => null,
        ], $destinations)]);
    }
}
