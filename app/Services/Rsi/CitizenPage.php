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
 *
 * When RSI answers "too many requests" or "service unavailable", nobody asks it anything for a while (Pace):
 * not the look-ups in the background, and not a person who wants their pilot verified either. When it refuses
 * several profile pages in a row, no profile page is asked for a while. Whoever calls this has taken a turn in
 * the pace before: the look-ups wait for theirs, a person is only counted.
 */
class CitizenPage
{
    private const SITE = 'https://robertsspaceindustries.com';

    public function __construct(private readonly Pace $pace) {}

    /**
     * @return CitizenProfile|null null when RSI has no pilot of this name
     *
     * @throws RsiUnreachable
     */
    public function find(string $name): ?CitizenProfile
    {
        if ($this->pace->pausedFor(Pace::PROFILES) > 0) {
            throw new RsiUnreachable('RSI asked for a break or refuses profile pages, and that is not over yet.');
        }

        try {
            $response = Http::withUserAgent(config('killboard.user_agent'))
                ->timeout(config('killboard.rsi.timeout'))
                ->connectTimeout(config('killboard.rsi.timeout'))
                ->get(config('killboard.rsi.profile_url').'/'.rawurlencode($name));
        } catch (ConnectionException|RequestException $exception) {
            throw new RsiUnreachable('RSI did not answer.', previous: $exception);
        }

        if ($response->notFound()) {
            $this->pace->answered(Pace::PROFILES);

            return null;
        }

        if ($response->tooManyRequests() || $response->status() === 503) {
            $this->pace->pause($response->header('Retry-After'));
        }

        if ($response->unauthorized() || $response->forbidden()) {
            $this->pace->refused(Pace::PROFILES, Str::lower($name), $response->status());
        }

        if (! $response->ok()) {
            throw new RsiUnreachable("RSI answered with status {$response->status()}.");
        }

        $profile = $this->read($response->body(), $name);
        // Only now: a page that is not this pilot's profile, sent with the status of a good answer, is no answer.
        $this->pace->answered(Pace::PROFILES);

        return $profile;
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
            avatar: $this->picture($page->querySelector('.profile .thumb img')),
            bio: trim($bio),
            organization: $this->organization($page->querySelector('.main-org')),
        );
    }

    /**
     * The grey figure RSI shows for a pilot without a picture, and the emblem it lends to an organization without
     * one, count as no picture.
     */
    private function picture(?Element $image): ?string
    {
        $url = $this->imageUrl($image);

        return $url !== null && RsiPictures::isStock($url) ? null : $url;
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
            'logo' => $this->picture($box->querySelector('.thumb img')),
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
