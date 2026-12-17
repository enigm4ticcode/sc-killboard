<?php

namespace App\Listeners;

use SocialiteProviders\Discord\Provider;
use SocialiteProviders\Manager\SocialiteWasCalled;

/**
 * Teaches Socialite the "discord" driver. Laravel finds this listener by itself.
 */
class AddDiscordToSocialite
{
    public function handle(SocialiteWasCalled $event): void
    {
        $event->extendSocialite('discord', Provider::class);
    }
}
