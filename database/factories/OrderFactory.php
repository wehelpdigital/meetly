<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * A new order from the meeting's chat, for a product of its seller (room_id: a room id the test gives).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->name();

        return [
            'product_id' => Product::factory(),
            'user_id' => fn (array $attributes) => Product::withTrashed()->find($attributes['product_id'])->user_id,
            'room_id' => 0,
            'session_id' => 0,
            'source' => 'chat',
            'person_key' => 'n:'.mb_strtolower($name),
            'name' => $name,
            'times' => 1,
            'quantity' => 1,
            'status' => 'new',
            'first_at' => now(),
            'last_at' => now(),
        ];
    }

    /** Marked paid by the seller. */
    public function paid(): static
    {
        return $this->state(fn () => ['status' => 'paid', 'paid_at' => now()]);
    }

    /** From a comment on Facebook. */
    public function fromFacebook(): static
    {
        return $this->state(fn (array $attributes) => ['source' => 'facebook', 'person_key' => 'fb:'.fake()->numerify('########')]);
    }
}
