<?php

namespace Database\Factories;

use App\Models\Deck;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Deck>
 */
class DeckFactory extends Factory
{
    /**
     * A desktop deck of two slides: a title and a line of text.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => Str::title(fake()->words(3, true)),
            'width' => 1920,
            'height' => 1080,
            'doc' => ['v' => 1, 'slides' => [
                ['id' => 's1', 'bg' => ['t' => 'color', 'c' => '#ffffff'], 'els' => [
                    ['id' => 'e1', 't' => 'text', 'x' => 160, 'y' => 380, 'w' => 1600, 'h' => 200, 'tx' => 'Welcome', 'fs' => 120, 'c' => '#0f1024'],
                ]],
                ['id' => 's2', 'bg' => ['t' => 'color', 'c' => '#0f1024'], 'els' => [
                    ['id' => 'e2', 't' => 'text', 'x' => 160, 'y' => 440, 'w' => 1600, 'h' => 120, 'tx' => 'Thank you', 'fs' => 90, 'c' => '#ffffff'],
                ]],
            ]],
            'slide_count' => 2,
            'version' => 1,
            'play_token' => Str::random(40),
        ];
    }

    /** A tall deck for phones (9:16). */
    public function mobile(): static
    {
        return $this->state(fn () => ['width' => 1080, 'height' => 1920]);
    }
}
