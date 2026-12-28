<?php

namespace Database\Factories;

use App\Models\CrmTag;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CrmTag>
 */
class CrmTagFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => ucfirst(fake()->unique()->words(2, true)),
            'color' => fake()->randomElement(array_keys(CrmTag::COLORS)),
        ];
    }
}
