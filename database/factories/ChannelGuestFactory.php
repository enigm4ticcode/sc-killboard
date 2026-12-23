<?php

namespace Database\Factories;

use App\Models\ChannelGuest;
use App\Models\DiscordChannel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChannelGuest>
 */
class ChannelGuestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['discord_channel_id' => DiscordChannel::factory()->shared(), 'user_id' => User::factory()];
    }
}
