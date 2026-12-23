<?php

namespace Database\Factories;

use App\Models\EndedChannel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EndedChannel>
 */
class EndedChannelFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'name' => 'Sample Wing', 'owner_id' => User::factory()];
    }
}
