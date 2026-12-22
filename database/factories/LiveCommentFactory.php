<?php

namespace Database\Factories;

use App\Models\LiveComment;
use App\Models\LiveStream;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LiveComment>
 */
class LiveCommentFactory extends Factory
{
    /**
     * A YouTube comment under a live video.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'live_stream_id' => LiveStream::factory(),
            'room_id' => 1,
            'platform' => 'youtube',
            'target' => 'd1',
            'external_id' => fake()->unique()->uuid(),
            'author' => fake()->name(),
            'body' => fake()->sentence(),
            'posted_at' => now(),
        ];
    }
}
