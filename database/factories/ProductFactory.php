<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * A product with a price, a link and a code.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->words(2, true),
            'price' => '₱'.fake()->numberBetween(99, 2999),
            'description' => fake()->sentence(),
            'link' => 'https://shop.example.com/'.fake()->slug(2),
            'code' => strtoupper(fake()->unique()->bothify('??##')),
            'token' => Str::lower(Str::random(10)),
            'position' => 0,
        ];
    }
}
