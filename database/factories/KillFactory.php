<?php

namespace Database\Factories;

use App\Models\Kill;
use App\Models\Player;
use App\Models\Ship;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Kill>
 */
class KillFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'environment' => Kill::LIVE,
            'vehicle_id' => (string) fake()->unique()->numberBetween(10 ** 11, 10 ** 12),
            'destroyed_at' => fake()->dateTimeBetween('-5 days'),
            'ship_id' => Ship::factory(),
            'killer_id' => Player::factory(),
            'victim_id' => Player::factory(),
            'victim_game_id' => (string) fake()->unique()->numberBetween(10 ** 11, 10 ** 12),
            'is_own_loss' => false,
            'reason' => 'Combat',
            'system' => 'Stanton',
            'place' => 'Daymar',
            'place_source' => 'log',
            'game_version' => '4.10.3',
            'reports_count' => 1,
        ];
    }

    public function ownLoss(): static
    {
        return $this->state(['is_own_loss' => true, 'killer_id' => null, 'reason' => 'Collision']);
    }

    public function testServer(): static
    {
        return $this->state(['environment' => 'PTU']);
    }
}
