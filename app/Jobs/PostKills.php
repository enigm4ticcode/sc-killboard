<?php

namespace App\Jobs;

use App\Models\DiscordChannel;
use App\Models\Kill;
use App\Services\Board;
use App\Services\Discord\Channels;
use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordRefused;
use App\Services\Discord\DiscordUnavailable;
use App\Services\Discord\KillMessage;
use App\Services\Discord\WebhookGone;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Posts one message with a player's new kills in one channel in Discord. While Discord is away or wants fewer
 * requests, the job waits and comes back, for some hours: after that the kills are no news any more.
 */
class PostKills implements ShouldQueue
{
    use Queueable;

    private const int HOURS = 3;

    public int $maxExceptions = 3;

    public int $timeout = 30;

    /**
     * @param  list<int>  $killIds  as many as fit into one message (KillMessage::MOST)
     */
    public function __construct(public readonly int $channelId, public readonly array $killIds)
    {
        $this->onQueue('discord');
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(self::HOURS);
    }

    public function handle(DiscordApi $discord, Channels $channels): void
    {
        $channel = DiscordChannel::query()->working()->find($this->channelId);
        // Not those that were taken off the board since.
        $kills = Kill::query()->onTheBoard()->with(Board::KILL_RELATIONS)->whereKey($this->killIds)
            ->orderBy('destroyed_at')->orderBy('id')->get();

        if ($channel === null || $kills->isEmpty()) {
            return;
        }

        try {
            $discord->post($channel->webhook(), KillMessage::of($kills, $channel->locale));
        } catch (WebhookGone $exception) {
            $channels->fail($channel, $exception);
        } catch (DiscordUnavailable $exception) {
            // Not all of them in the same second.
            $this->release($exception->retryAfter + random_int(0, 5));
        } catch (DiscordRefused $exception) {
            // The same message would be refused again.
            report($exception);
        }
    }
}
