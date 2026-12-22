<?php

namespace Database\Factories;

use App\Models\MeetPoll;
use App\Models\MeetRoom;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A draft poll with three options in a meeting of its own (the meet tables have no factories: the room is made here).
 *
 * @extends Factory<MeetPoll>
 */
class MeetPollFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'usersId' => User::factory(),
            'roomId' => fn (array $attributes) => MeetRoom::create([
                'usersId' => $attributes['usersId'], 'code' => MeetRoom::newCode(), 'title' => 'Team sync', 'mode' => 'meeting', 'engine' => 'p2p',
                'settings' => [], 'status' => 'idle', 'delete_status' => 'active',
            ])->id,
            'question' => rtrim(fake()->sentence(6), '.').'?',
            'options' => ['Yes', 'No', 'Not sure yet'],
            'multi' => false,
            'quiz' => false,
            'status' => 'draft',
        ];
    }

    /** In $room (its owner's). */
    public function forRoom(MeetRoom $room): static
    {
        return $this->state(['roomId' => $room->id, 'usersId' => $room->usersId]);
    }

    /** Launched: people can answer now. */
    public function open(): static
    {
        return $this->state(['status' => 'open', 'openedAt' => now()]);
    }

    /** A quiz whose right answer is option $correct. */
    public function quiz(int $correct = 0): static
    {
        return $this->state(['quiz' => true, 'correct' => [$correct]]);
    }
}
