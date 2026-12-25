<?php

namespace Database\Factories;

use App\Models\AiClipRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AiClipRun>
 */
class AiClipRunFactory extends Factory
{
    /**
     * A 10-minute video read for YouTube Shorts.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'token' => Str::random(40),
            'subject' => hash('sha256', Str::random(16)),
            'seconds' => 600,
            'minutes' => 10,
            'calls' => 0,
            'calls_allowed' => 10,
            'platform' => 'shorts',
            'settings' => ['min' => 20, 'max' => 60, 'count' => 5, 'language' => ''],
            'provider' => null,
        ];
    }
}
