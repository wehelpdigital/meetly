<?php

namespace Database\Factories;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CrmActivity>
 */
class CrmActivityFactory extends Factory
{
    /**
     * A registration, for a contact's own account.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contact_id' => CrmContact::factory(),
            'user_id' => fn (array $attributes) => CrmContact::find($attributes['contact_id'])?->user_id,
            'kind' => 'registered',
            'at' => now()->subDay(),
            'seconds' => 0,
            'quantity' => 1,
        ];
    }
}
