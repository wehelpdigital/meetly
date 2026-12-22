<?php

namespace Database\Factories;

use App\Models\Certificate;
use App\Models\CertificateDesign;
use App\Services\Certificates\Certificates;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Certificate>
 */
class CertificateFactory extends Factory
{
    /**
     * A certificate given with a design of its owner's, for a meeting held today.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->name();

        return [
            'design_id' => CertificateDesign::factory(),
            'user_id' => fn (array $attributes) => CertificateDesign::find($attributes['design_id'])?->user_id,
            'room_id' => null,
            'person_key' => 'n:'.mb_strtolower($name),
            'name' => $name,
            'email' => fake()->unique()->safeEmail(),
            'event' => 'Online Selling 101',
            'held_on' => now('Asia/Manila')->format('Y-m-d'),
            'minutes' => 90,
            'code' => fn () => Certificates::newCode(),
            'snapshot' => fn (array $attributes) => CertificateDesign::find($attributes['design_id'])?->page() + ['logo' => null],
        ];
    }

    /** Taken back by the host. */
    public function revoked(): static
    {
        return $this->state(fn () => ['revoked_at' => now()]);
    }
}
