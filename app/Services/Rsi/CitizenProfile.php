<?php

namespace App\Services\Rsi;

/**
 * What a pilot shows publicly on their RSI profile page.
 */
final readonly class CitizenProfile
{
    /**
     * @param  string  $name  the handle in RSI's own spelling
     * @param  string  $bio  everything the pilot wrote about themselves
     * @param  array{sid: string, name: string, logo: string|null}|null  $organization  null when the pilot has no main organization or hides it
     */
    public function __construct(
        public string $name,
        public ?string $avatar,
        public string $bio,
        public ?array $organization,
    ) {}
}
