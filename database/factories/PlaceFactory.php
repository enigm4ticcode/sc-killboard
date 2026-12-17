<?php

namespace Database\Factories;

use App\Models\Place;
use App\Services\Places\PlaceText;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Place>
 */
class PlaceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'system' => 'Stanton',
            'name' => ucfirst(fake()->unique()->lexify('??????')).' Station',
            'name_key' => fn (array $attributes): string => PlaceText::key($attributes['name']),
            'kind' => 'Manmade',
        ];
    }
}
