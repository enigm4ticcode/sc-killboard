<?php

namespace Database\Factories;

use App\Enums\ChannelPurpose;
use App\Models\DiscordChannel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DiscordChannel>
 */
class DiscordChannelFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'purpose' => ChannelPurpose::Kills,
            'webhook_id' => (string) fake()->unique()->numberBetween(10 ** 17, 10 ** 18),
            'token' => Str::random(68),
            'is_ours' => true,
            'guild_id' => (string) fake()->numberBetween(10 ** 17, 10 ** 18),
            'channel_id' => (string) fake()->unique()->numberBetween(10 ** 17, 10 ** 18),
            'locale' => 'en',
        ];
    }

    /**
     * With a name and an invitation for others.
     */
    public function shared(string $name = 'Sample Wing'): static
    {
        return $this->state(fn (): array => ['name' => $name, 'invitation' => Str::random(24)]);
    }

    /**
     * One of the site's own channels.
     */
    public function ofSite(ChannelPurpose $purpose): static
    {
        return $this->state(['user_id' => null, 'purpose' => $purpose]);
    }
}
