<?php

namespace Database\Factories;

use App\Models\CrmField;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CrmField>
 */
class CrmFieldFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'label' => ucfirst(fake()->unique()->words(2, true)),
            'key' => fn (array $attributes) => Str::slug(Str::ascii($attributes['label']), '_'),
            'type' => 'text',
            'options' => null,
            'position' => 0,
        ];
    }
}
