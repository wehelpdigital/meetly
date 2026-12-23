<?php

namespace Database\Factories;

use App\Models\StreamLicense;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StreamLicense>
 */
class StreamLicenseFactory extends Factory
{
    /**
     * A code no computer uses yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $code = 'MTLY-'.strtoupper(implode('-', str_split(fake()->unique()->regexify('[A-HJKMNP-Z2-9]{20}'), 5)));

        return [
            'user_id' => User::factory(),
            'code' => $code,
            'code_hash' => hash('sha256', str_replace('-', '', $code)),
        ];
    }

    /** Signed in on a computer, where the current app is running and ready. */
    public function ready(string $token = '', int $port = 47811): static
    {
        return $this->state(fn () => [
            'token_hash' => hash('sha256', $token !== '' ? $token : fake()->unique()->sha256()),
            'device_id' => fake()->md5(),
            'device_name' => 'STUDIO-PC',
            'app_version' => config('meetly.streaming.app_version'),
            'activated_at' => now(),
            'ready_at' => now(),
            'port' => $port,
        ]);
    }
}
