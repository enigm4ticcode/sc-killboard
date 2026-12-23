<?php

namespace App\Enums;

/**
 * What the site posts in a channel in Discord.
 */
enum ChannelPurpose: string
{
    /** A player's new kills. Every player can have a few of these. */
    case Kills = 'kills';

    /** What people report to the owner of the site, each in a thread of its own. The site has one. */
    case Feedback = 'feedback';

    /** The log (App\Services\Audit\AuditLog). The site has one. */
    case Log = 'log';
}
