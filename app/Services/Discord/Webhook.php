<?php

namespace App\Services\Discord;

/**
 * The address of a webhook, in its two parts. The address itself is always put together here, so the site never asks an
 * address that somebody else wrote.
 */
final readonly class Webhook
{
    private const string API = 'https://discord.com/api/v10';

    /** What Discord shows under "Copy webhook URL", also in its test versions. */
    private const string ADDRESS = '~^https://(?:(?:ptb|canary)\.)?discord(?:app)?\.com/api(?:/v\d{1,2})?/webhooks/(\d{15,25})/([\w-]{20,200})/?$~D';

    public function __construct(public string $id, #[\SensitiveParameter] public string $token) {}

    /**
     * The webhook of an address somebody copied in Discord, or null when it is no such address.
     */
    public static function fromAddress(#[\SensitiveParameter] string $address): ?self
    {
        return preg_match(self::ADDRESS, trim($address), $parts) === 1 ? new self($parts[1], $parts[2]) : null;
    }

    public function address(): string
    {
        return self::API."/webhooks/{$this->id}/{$this->token}";
    }
}
