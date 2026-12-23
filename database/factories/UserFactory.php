<?php

namespace Database\Factories;

use App\Enums\AdminRole;
use App\Models\User;
use App\Services\Terms;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'discord_id' => (string) fake()->unique()->numberBetween(10 ** 16, 10 ** 17),
            'name' => fake()->userName(),
            'avatar' => null,
            'remember_token' => Str::random(10),
            'terms_version' => Terms::version(),
        ];
    }

    /**
     * Somebody who runs the site, or helps with it.
     */
    public function admin(AdminRole $role = AdminRole::Full): static
    {
        return $this->state(['admin_role' => $role]);
    }

    /**
     * Somebody who has not agreed to the terms of use, or only to earlier ones.
     */
    public function hasNotAgreed(?string $earlier = null): static
    {
        return $this->state(['terms_version' => $earlier]);
    }
}
