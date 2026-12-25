<?php

namespace Database\Factories;

use App\Models\AiUsage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiUsage>
 */
class AiUsageFactory extends Factory
{
    /**
     * A window of AI clips read by Claude.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => null,
            'provider' => 'claude',
            'model' => 'claude-opus-5-6',
            'purpose' => 'clips.window',
            'input_tokens' => 3000,
            'output_tokens' => 800,
            'cost_usd' => 0.028,
            'ok' => true,
        ];
    }

    /** By Gemini, for less. */
    public function gemini(): static
    {
        return $this->state(fn () => ['provider' => 'gemini', 'model' => 'gemini-flash-latest', 'cost_usd' => 0.0029]);
    }
}
