<?php

namespace App\Services\Rsi;

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Reads a pilot's public profile page on robertsspaceindustries.com. The page also shows the pilot's main
 * organization, so one request is enough.
 */
class CitizenPage
{
    private const SITE = 'https://robertsspaceindustries.com';

    /**
     * @return CitizenProfile|null null when RSI has no pilot of this name
     *
     * @throws RsiUnreachable
     */
    public function find(string $name): ?CitizenProfile
    {
        try {
            $response = Http::withUserAgent(config('killboard.user_agent'))
                ->timeout(config('killboard.rsi.timeout'))
                ->connectTimeout(config('killboard.rsi.timeout'))
                ->get(config('killboard.rsi.profile_url').'/'.rawurlencode($name));
        } catch (ConnectionException|RequestException $exception) {
            throw new RsiUnreachable('RSI did not answer.', previous: $exception);
        }

        if ($response->notFound()) {
            return null;
        }

        if (! $response->ok()) {
            throw new RsiUnreachable("RSI answered with status {$response->status()}.");
        }

        return $this->read($response->body(), $name);
    }

    private function read(string $html, string $name): CitizenProfile
    {
        $page = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $handle = $this->text($page->querySelector('.profile .info .entry:nth-of-type(2) .value'));

        if (Str::lower($handle) !== Str::lower($name)) {
            throw new RsiUnreachable('RSI answered with a page that is not the profile of this pilot.');
        }

        $bio = '';

        foreach ($page->querySelectorAll('.profile-content > .right-col') as $element) {
            $bio .= $this->text($element).' ';
        }

        return new CitizenProfile(
            name: $handle,
            avatar: $this->avatar($page->querySelector('.profile .thumb img')),
            bio: trim($bio),
            organization: $this->organization($page->querySelector('.main-org')),
        );
    }

    private function avatar(?Element $image): ?string
    {
        $url = $this->imageUrl($image);

        // The grey figure RSI shows for pilots without a picture.
        return $url !== null && str_contains($url, '/avatar_default') ? null : $url;
    }

    /**
     * RSI marks the box "visibility-V" when the organization is public. Hidden and redacted ones have other
     * letters; their box can still hold the link and the logo, which must not be used.
     *
     * @return array{sid: string, name: string, logo: string|null}|null
     */
    private function organization(?Element $box): ?array
    {
        if ($box === null) {
            throw new RsiUnreachable('The profile page has no organization box; its layout may have changed.');
        }

        if (! $box->classList->contains('visibility-V')) {
            return null;
        }

        $link = (string) $box->querySelector('a[href*="/orgs/"]')?->getAttribute('href');
        $name = $this->text($box->querySelector('.info .entry .value'));

        if (preg_match('~/orgs/([A-Za-z0-9_-]{1,32})$~', $link, $matches) !== 1 || $name === '') {
            throw new RsiUnreachable('The organization box cannot be read; its layout may have changed.');
        }

        return [
            'sid' => Str::upper($matches[1]),
            'name' => Str::limit($name, 128, ''),
            'logo' => $this->imageUrl($box->querySelector('.thumb img')),
        ];
    }

    /**
     * An absolute https address on RSI's own hosts, or null for anything else.
     */
    private function imageUrl(?Element $image): ?string
    {
        $url = trim((string) $image?->getAttribute('src'));

        if (str_starts_with($url, '//')) {
            $url = "https:{$url}";
        } elseif (str_starts_with($url, '/')) {
            $url = self::SITE.$url;
        }

        $isOnRsi = preg_match('~^https://([a-z0-9-]+\.)*robertsspaceindustries\.com/[^\s"\'<>\\\\]+$~i', $url) === 1;

        return $isOnRsi && strlen($url) <= 255 ? $url : null;
    }

    private function text(?Element $element): string
    {
        return Str::squish((string) $element?->textContent);
    }
}
