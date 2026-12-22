<?php

namespace Database\Factories;

use App\Models\SocialPost;
use App\Models\StreamDestination;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialPost>
 */
class SocialPostFactory extends Factory
{
    /**
     * A video posted on a Facebook Page.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'destination_id' => StreamDestination::factory()->facebookPage(),
            'user_id' => fn (array $post) => StreamDestination::find($post['destination_id'])?->user_id,
            'platform' => 'facebook',
            'kind' => 'video',
            'where_name' => fn (array $post) => (string) StreamDestination::find($post['destination_id'])?->name,
            'title' => ucfirst(fake()->words(3, true)),
            'external_id' => fake()->numerify('7##########'),
            'url' => null,
            'status' => 'published',
            'publish_at' => null,
        ];
    }

    /** Waiting to go public at $at. */
    public function scheduled(\DateTimeInterface $at): static
    {
        return $this->state(fn () => ['status' => 'scheduled', 'publish_at' => $at]);
    }
}
