<?php

namespace App\Services\Discord;

/**
 * How it ended when somebody was to choose a channel, or was invited to one. The words for players are in
 * lang/<locale>/site.php under "flash.discord.".
 */
enum ChoiceOutcome: string
{
    case Added = 'added';
    case Already = 'already';
    case Cancelled = 'cancelled';
    case Failed = 'failed';
    case TooMany = 'too_many';

    /** One that had stopped working was chosen again. */
    case Mended = 'mended';

    /** For an invitation to somebody else's channel. */
    case Joined = 'joined';
    case Full = 'full';

    public function isTrouble(): bool
    {
        return $this === self::Failed || $this === self::TooMany;
    }
}
