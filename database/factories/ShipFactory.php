<?php

namespace Database\Factories;

use App\Enums\ShipKind;
use App\Models\Ship;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ship>
 */
class ShipFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = ucfirst(fake()->unique()->lexify('??????'));

        return [
            'class_name' => "TEST_{$name}",
            'name' => $name,
            'manufacturer_code' => 'TEST',
            'manufacturer_name' => 'Test Shipyards',
            'kind' => ShipKind::Ship,
            'length' => fake()->randomFloat(1, 10, 250),
            'beam' => fake()->randomFloat(1, 8, 120),
            'details_synced_at' => now(),
        ];
    }
}
