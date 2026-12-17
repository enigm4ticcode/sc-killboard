<?php

namespace Database\Factories;

use App\Models\Player;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Player>
 */
class PlayerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->lexify('Pilot_??????'),
            'avatar' => null,
            'profile_checked_at' => now(),
        ];
    }

    public function verified(): static
    {
        return $this->state(['verified_at' => now()]);
    }
}
