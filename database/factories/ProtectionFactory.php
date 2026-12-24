<?php

namespace Database\Factories;

use App\Enums\HoldDelay;
use App\Models\Protection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Protection>
 */
class ProtectionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'delay' => HoldDelay::HalfHour,
            'ends_at' => now()->addDays(30),
        ];
    }
}
