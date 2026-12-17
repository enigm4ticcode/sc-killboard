<?php

namespace Database\Factories;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Organization>
 */
class OrganizationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'spectrum_id' => strtoupper(fake()->unique()->lexify('??????')),
            'name' => fake()->company(),
            'icon' => null,
        ];
    }
}
