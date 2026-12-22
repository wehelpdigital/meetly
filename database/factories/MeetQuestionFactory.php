<?php

namespace Database\Factories;

use App\Models\MeetQuestion;
use App\Models\MeetRoom;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A new question someone asked, in a webinar of its own (the meet tables have no factories: the room is made here).
 *
 * @extends Factory<MeetQuestion>
 */
class MeetQuestionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'roomId' => fn () => MeetRoom::create([
                'usersId' => User::factory()->create()->id, 'code' => MeetRoom::newCode(), 'title' => 'Product launch', 'mode' => 'webinar', 'engine' => 'p2p',
                'settings' => [], 'status' => 'idle', 'delete_status' => 'active',
            ])->id,
            'participantId' => fake()->unique()->numberBetween(1, 1000000),
            'peerId' => (string) Str::uuid(),
            'name' => fake()->firstName(),
            'body' => rtrim(fake()->sentence(8), '.').'?',
            'status' => 'new',
        ];
    }

    /** In $room. */
    public function forRoom(MeetRoom $room): static
    {
        return $this->state(['roomId' => $room->id]);
    }
}
