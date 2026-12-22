<?php

namespace Database\Factories;

use App\Models\MeetPoll;
use App\Models\MeetPollVote;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Someone's answer (the first option) to an open poll.
 *
 * @extends Factory<MeetPollVote>
 */
class MeetPollVoteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pollId' => MeetPoll::factory()->open(),
            'roomId' => fn (array $attributes) => MeetPoll::find($attributes['pollId'])->roomId,
            'participantId' => fake()->unique()->numberBetween(1, 1000000),
            'peerId' => (string) Str::uuid(),
            'name' => fake()->firstName(),
            'choices' => [0],
        ];
    }
}
