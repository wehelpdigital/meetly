<?php

namespace Database\Factories;

use App\Models\MeetSceneTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MeetSceneTemplate>
 */
class MeetSceneTemplateFactory extends Factory
{
    /**
     * A small scene: the people in the left two thirds, a title on the right.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = ucfirst(fake()->words(2, true));

        return [
            'usersId' => User::factory(),
            'name' => $name,
            'scene' => json_encode([
                'n' => $name,
                'items' => [
                    ['id' => 'people', 't' => 'people', 'x' => 0, 'y' => 0, 'w' => 0.66, 'h' => 1],
                    ['id' => 'title', 't' => 'text', 'x' => 0.68, 'y' => 0.4, 'w' => 0.3, 'h' => 0.2, 'tx' => $name, 's' => 0.06, 'c' => '#ffffff'],
                ],
            ]),
        ];
    }
}
