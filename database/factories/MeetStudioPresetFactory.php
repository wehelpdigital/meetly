<?php

namespace Database\Factories;

use App\Models\MeetStudioPreset;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MeetStudioPreset>
 */
class MeetStudioPresetFactory extends Factory
{
    /**
     * Two scenes: the people with a dark look, then a title over a brand backdrop.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = ucfirst(fake()->words(2, true));

        return [
            'usersId' => User::factory(),
            'name' => $name,
            'preset' => json_encode([
                'v' => 1,
                'live' => 0,
                'scenes' => [
                    ['n' => 'Talk', 'items' => [['id' => 'people', 't' => 'people', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]], 'st' => ['layout' => 'speaker', 'backdrop' => 'dark']],
                    ['n' => $name, 'items' => [['id' => 'title', 't' => 'text', 'x' => 0.1, 'y' => 0.4, 'w' => 0.8, 'h' => 0.2, 'tx' => $name]], 'st' => ['backdrop' => 'brand']],
                ],
            ]),
        ];
    }
}
