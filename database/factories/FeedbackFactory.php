<?php

namespace Database\Factories;

use App\Enums\FeedbackKind;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Feedback>
 */
class FeedbackFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => FeedbackKind::Bug,
            'text' => fake()->sentence(),
            'page' => '/kills',
            'browser' => 'Test browser',
            'app_version' => '0.6.1',
        ];
    }
}
