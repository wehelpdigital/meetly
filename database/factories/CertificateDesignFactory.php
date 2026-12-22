<?php

namespace Database\Factories;

use App\Models\CertificateDesign;
use App\Models\User;
use App\Services\Certificates\Certificates;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CertificateDesign>
 */
class CertificateDesignFactory extends Factory
{
    /**
     * The "Classic gold" template on A4, landscape.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Classic gold',
            'paper' => 'a4',
            'orientation' => 'landscape',
            'width_mm' => 297,
            'height_mm' => 210,
            'design' => fn (array $attributes) => Certificates::normalize(Certificates::fromTemplate('classic-gold', 297, 210), (int) $attributes['user_id']),
        ];
    }

    /** Another paper (a key of Certificates::PAPERS), portrait or landscape. */
    public function paper(string $paper, string $orientation = 'landscape'): static
    {
        [$w, $h] = Certificates::size($paper, $orientation, 200, 150);

        return $this->state(fn () => ['paper' => $paper, 'orientation' => $orientation, 'width_mm' => $w, 'height_mm' => $h]);
    }
}
