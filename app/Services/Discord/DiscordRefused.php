<?php

namespace App\Services\Discord;

use RuntimeException;

/**
 * Discord does not want this message in this channel, and would not want it later either. The code says why.
 *
 * @see https://docs.discord.com/developers/topics/opcodes-and-status-codes
 */
class DiscordRefused extends RuntimeException
{
    /** A forum wants every post to have a tag. */
    public const int NEEDS_A_TAG = 40067;

    /** The channel is a forum, and the message was not meant for one. */
    public const int IS_A_FORUM = 220001;

    /** The message was to open a thread, and the channel is not a forum. */
    public const int IS_NO_FORUM = 220003;

    public function __construct(string $message, public readonly ?int $reason = null)
    {
        parent::__construct($message);
    }

    /**
     * Whether it is about the channel, so that every other message there would be refused as well.
     */
    public function isAboutTheChannel(): bool
    {
        return in_array($this->reason, [self::NEEDS_A_TAG, self::IS_NO_FORUM, self::IS_A_FORUM], true);
    }
}
