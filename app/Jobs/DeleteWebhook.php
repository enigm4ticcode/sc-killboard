<?php

namespace App\Jobs;

use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordRefused;
use App\Services\Discord\DiscordUnavailable;
use App\Services\Discord\Webhook;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Deletes a webhook in Discord that the site no longer uses, so that nothing is left behind in somebody's channel.
 * Encrypted, because the job holds the secret of the webhook while it waits.
 */
class DeleteWebhook implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    /** @var list<int> */
    public array $backoff = [60, 600, 3600, 21600, 57600];

    public int $timeout = 30;

    public function __construct(public readonly string $id, #[\SensitiveParameter] public readonly string $token)
    {
        $this->onQueue('discord');
    }

    /**
     * @throws DiscordRefused|DiscordUnavailable
     */
    public function handle(DiscordApi $discord): void
    {
        $discord->delete(new Webhook($this->id, $this->token));
    }
}
