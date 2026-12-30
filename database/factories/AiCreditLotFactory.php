<?php

namespace Database\Factories;

use App\Models\AiCreditLot;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiCreditLot>
 */
class AiCreditLotFactory extends Factory
{
    /**
     * A paid pack of 100 credits, a year to use them.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'credits' => 100,
            'used' => 0,
            'source' => 'payment',
            'title' => 'LemonJuice AI credits — 100 AI credits',
            'reference' => null,
            'expires_at' => now()->addDays(365),
        ];
    }

    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => now()->subDay()]);
    }
}
