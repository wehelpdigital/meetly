<?php

namespace Database\Factories;

use App\Models\CloudApp;
use App\Models\CloudDrive;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CloudDrive>
 */
class CloudDriveFactory extends Factory
{
    /**
     * A Google Drive with a fresh access token, connected through Meetly's Google project (made when there is none).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => 'google',
            'client_id' => fn () => (CloudApp::for('google') ?? CloudApp::factory()->create())->client_id,
            'access_token' => 'ya29.'.fake()->md5(),
            'refresh_token' => '1//'.fake()->md5(),
            'token_expires_at' => now()->addHour(),
            'account_name' => fake()->name(),
            'account_email' => fake()->safeEmail(),
            'folder_id' => fake()->regexify('[A-Za-z0-9_-]{33}'),
            'auto_save' => true,
        ];
    }

    public function dropbox(): static
    {
        return $this->state(fn () => [
            'provider' => 'dropbox',
            'client_id' => fn () => (CloudApp::for('dropbox') ?? CloudApp::factory()->dropbox()->create())->client_id,
            'access_token' => 'sl.'.fake()->md5(),
            'refresh_token' => fake()->regexify('[A-Za-z0-9]{40}'),
            'folder_id' => null,
        ]);
    }

    /** The access token has run out: the next call renews it. */
    public function expired(): static
    {
        return $this->state(fn () => ['token_expires_at' => now()->subMinute()]);
    }
}
