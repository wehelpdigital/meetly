<?php

namespace Database\Factories;

use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\Teams\Teams;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TeamMember>
 */
class TeamMemberFactory extends Factory
{
    /**
     * Someone who joined and may open every part of the account their team covers.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $user = User::factory();

        return [
            'team_id' => Team::factory(),
            'user_id' => $user,
            'email' => fn (array $attributes) => User::find($attributes['user_id'])?->email ?? fake()->safeEmail(),
            'sections' => array_keys(Teams::SECTIONS),
            'status' => TeamMember::ACTIVE,
            'invited_at' => now()->subDay(),
            'joined_at' => now()->subHours(20),
        ];
    }

    /** Invited and not joined yet (the link's hash is that of "invite-token"). */
    public function invited(string $email = 'new.member@example.com'): static
    {
        return $this->state(fn () => [
            'user_id' => null,
            'email' => $email,
            'status' => TeamMember::INVITED,
            'token_hash' => hash('sha256', 'invite-token'),
            'joined_at' => null,
        ]);
    }

    /** @param  list<string>  $sections */
    public function only(array $sections): static
    {
        return $this->state(fn () => ['sections' => $sections]);
    }
}
