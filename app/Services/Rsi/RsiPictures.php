<?php

namespace App\Services\Rsi;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Downloads the picture a profile page names. Anybody can put any address into their own profile, so only RSI's
 * own hosts are ever asked, over https, also after a redirect, and never for more than a small picture. Every
 * request takes its turn in the pace (Pace).
 *
 * RSI has three kinds of answer. A picture, or "there is none here" (not found, gone): that is final for this
 * address. "Too many requests" or "service unavailable": everybody waits for as long as RSI says. Everything else
 * (a refusal, an error, a web page or nothing at all where the picture should be, an answer that breaks off, a
 * request sent on to somewhere it is not followed) says nothing about the pilot: the copy the site has stays, and
 * the address is left alone for a while before it is asked for again. The same goes for an address on a host
 * that is not asked at all.
 */
class RsiPictures
{
    /** RSI sends these pictures 165 pixels wide, a few thousand bytes. Whatever is far bigger is no such picture. */
    private const int MAX_BYTES = 2 * 1024 * 1024;

    private const int MAX_REDIRECTS = 3;

    /**
     * Seconds for which an address is left alone after it failed: an hour the first time, then a day, a week, and
     * a month every time after that. Asked every minute, one dead address would cost RSI 1,440 requests a day, for
     * good; this way it is about a dozen a year.
     */
    private const array LEFT_ALONE = [3600, 86400, 604800, 2592000];

    /** The owner is told about a host that is not asked once a day, however many pictures are on it. */
    private const string HOST_REPORTED = 'rsi.picture-host-reported';

    public function __construct(private readonly Pace $pace) {}

    /**
     * The grey figure RSI shows for a pilot without a picture, and the emblems it lends to an organization
     * without one. They are no picture of anybody, and are recognized by their address.
     */
    public static function isStock(string $address): bool
    {
        return str_contains($address, '/avatar_default') || str_contains($address, '/organization/defaults/');
    }

    /**
     * @return string|null the bytes RSI sent, or null when there is no picture to be had at this address
     *
     * @throws RsiUnreachable when RSI cannot be asked right now, or gave no clear answer; the same address is worth another try later
     */
    public function download(string $address): ?string
    {
        if ($this->leftAlone([$address]) !== []) {
            throw new RsiUnreachable('This address is not asked for now: it failed not long ago, or it is not on one of RSI\'s hosts.');
        }

        $from = $address;
        $asked = [];

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if ($this->pace->wait(Pace::PICTURES) > 0) {
                throw new RsiUnreachable('It is not the turn of this picture yet.');
            }

            try {
                $response = $this->ask($from);
                $asked[] = $from;
                $next = $response->redirect() ? $this->target($asked, $response) : null;
                $bytes = $response->successful() ? $this->read($response) : null;
            } catch (RsiUnreachable $exception) {
                throw $this->failed($address, $exception);
            }

            if ($next !== null) {
                $from = $next;

                continue;
            }

            if ($response->tooManyRequests() || $response->status() === 503) {
                $this->pace->pause($response->header('Retry-After'));

                throw new RsiUnreachable("RSI answered with status {$response->status()}.");
            }

            if ($response->successful() || in_array($response->status(), [404, 410], true)) {
                $this->pace->answered(Pace::PICTURES);

                return $bytes;
            }

            // One refused picture is left alone like any other that failed. Only several in a row stop the pictures.
            if ($response->unauthorized() || $response->forbidden()) {
                $this->pace->refused(Pace::PICTURES, $address, $response->status());
            }

            throw $this->failed($address, new RsiUnreachable("RSI answered with status {$response->status()}."));
        }

        throw $this->failed($address, new RsiUnreachable('RSI sent the request on more often than is followed.'));
    }

    /**
     * An address on a host that is not asked keeps its row as it is, with the copy it has: RSI may have moved its
     * pictures to another host of its own, and that says nothing about the pilot. The owner is told, and the
     * picture comes as soon as the host is among killboard.pictures.hosts.
     *
     * @param  list<string>  $addresses
     * @return list<string> those of them that are not asked for now: they failed not long ago, or they are not on one of RSI's hosts
     */
    public function leftAlone(array $addresses): array
    {
        $addresses = array_values(array_unique($addresses));
        $known = $addresses === [] ? [] : Cache::many(array_map(self::failedKey(...), $addresses));
        $outside = array_values(array_filter($addresses, fn (string $address): bool => ! $this->isAllowed($address)));

        if ($outside !== []) {
            $this->tellAbout($outside[0]);
        }

        return array_values(array_filter(
            $addresses,
            fn (string $address): bool => in_array($address, $outside, true) || ($known[self::failedKey($address)]['until'] ?? 0) > now()->getTimestamp(),
        ));
    }

    /**
     * Says once a day that a picture is somewhere pictures are not downloaded from. Only the part before the path
     * is named, and only if it is made of the letters such a part has: the rest was written by somebody else.
     */
    private function tellAbout(string $address): void
    {
        if (! Cache::add(self::HOST_REPORTED, true, 86400)) {
            return;
        }

        $where = preg_match('~^[a-z][a-z0-9+.-]{0,15}://[a-z0-9.:@\[\]_-]{1,255}~i', $address, $parts) === 1 ? $parts[0] : 'an address that cannot be read';

        report(new RsiUnreachable("A picture is at {$where}, and pictures are only downloaded over https from the hosts in killboard.pictures.hosts. It is not asked for, and the copy from before stays. If the host is RSI's own, add it there."));
    }

    /**
     * Notes that this address gave no clear answer, and for how long it is left alone now. The note outlives that
     * time by the longest there is, so that the next failure is known to be a later one, whenever it comes: the
     * address is only asked for again when its turn comes up among all that wait.
     */
    private function failed(string $address, RsiUnreachable $exception): RsiUnreachable
    {
        $times = (int) (Cache::get(self::failedKey($address))['times'] ?? 0) + 1;
        $seconds = self::LEFT_ALONE[min($times, count(self::LEFT_ALONE)) - 1];

        Cache::put(self::failedKey($address), ['times' => $times, 'until' => now()->getTimestamp() + $seconds], $seconds + max(self::LEFT_ALONE));

        return $exception;
    }

    /**
     * An address is up to 255 letters long, and so is a key in the cache.
     */
    private static function failedKey(string $address): string
    {
        return 'rsi.picture-failed.'.hash('xxh128', $address);
    }

    /**
     * The limit of time is for the wait until RSI begins to answer. The body is read afterwards, piece by piece
     * (read), and "read_timeout" is the longest wait for one piece: without it Guzzle waits a minute for each.
     *
     * @throws RsiUnreachable
     */
    private function ask(string $address): Response
    {
        try {
            return Http::withUserAgent(config('killboard.user_agent'))
                ->timeout(config('killboard.rsi.timeout'))
                ->connectTimeout(config('killboard.rsi.timeout'))
                ->withOptions(['allow_redirects' => false, 'stream' => true, 'read_timeout' => config('killboard.rsi.timeout')])
                ->get($address);
        } catch (ConnectionException $exception) {
            throw new RsiUnreachable('RSI did not answer.', previous: $exception);
        }
    }

    /**
     * Where RSI sends the request on to.
     *
     * @param  non-empty-list<string>  $asked  the addresses asked so far, the last one being the one that sent on
     *
     * @throws RsiUnreachable when it does not say where to, or names nothing an address can be made of, an address
     *                        that was asked already, or one that is not on RSI's hosts: none of that says there is no picture
     */
    private function target(array $asked, Response $response): string
    {
        if (trim($response->header('Location')) === '') {
            throw new RsiUnreachable("RSI answered with status {$response->status()} and did not say where the picture is.");
        }

        try {
            $target = (string) UriResolver::resolve(new Uri(end($asked)), new Uri(trim($response->header('Location'))));
        } catch (InvalidArgumentException $exception) {
            throw new RsiUnreachable('RSI sent the request on to something that is no address.', previous: $exception);
        }

        if (in_array($target, $asked, true)) {
            throw new RsiUnreachable('RSI sent the request on in a circle.');
        }

        if (! $this->isAllowed($target)) {
            $this->tellAbout($target);

            throw new RsiUnreachable('RSI sent the request on to a host that pictures are not downloaded from.');
        }

        return $target;
    }

    /**
     * The host has to be followed by the path at once: no port, no user name, nothing two programs could read differently.
     */
    private function isAllowed(string $address): bool
    {
        return preg_match('~^https://([a-z0-9.-]+)/~i', $address, $parts) === 1
            && in_array(strtolower($parts[1]), config('killboard.pictures.hosts'), true);
    }

    /**
     * Reads the body piece by piece and gives up as soon as it is too big, whatever size it was announced with, or
     * when the whole of it took longer than a request may take: a body that arrives a few bytes at a time passes
     * every limit there is for a single piece. A test with made-up answers cannot show the limits of time; they
     * were tried against a server that sends slowly.
     *
     * @return string|null null when it is a picture too big to be one of these
     *
     * @throws RsiUnreachable when what arrived is not a whole picture, or no picture at all
     */
    private function read(Response $response): ?string
    {
        $body = $response->toPsrResponse()->getBody();
        $announced = $response->header('Content-Length');
        $until = hrtime(true) + (int) config('killboard.rsi.timeout') * 1_000_000_000;
        $bytes = '';
        $isTooBig = false;

        try {
            while (! $body->eof() && ($piece = $body->read(65536)) !== '') {
                $bytes .= $piece;

                if (strlen($bytes) > self::MAX_BYTES) {
                    $isTooBig = true;

                    break;
                }

                if (hrtime(true) > $until) {
                    throw new RsiUnreachable('The picture took too long to arrive.');
                }
            }
        } catch (RsiUnreachable $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Guzzle has errors of its own for a body that stalls or ends before the length it was announced with.
            throw new RsiUnreachable('The picture did not arrive whole.', previous: $exception);
        }

        // Half a picture still opens, with the rest of the face in grey.
        if (! $isTooBig && ctype_digit($announced) && (int) $announced !== strlen($bytes)) {
            throw new RsiUnreachable('The picture arrived incomplete.');
        }

        if (self::isWebPage($response, $bytes)) {
            throw new RsiUnreachable('RSI sent a web page where the picture should be.');
        }

        if (! self::isPicture($bytes)) {
            throw new RsiUnreachable('RSI sent something that is no picture where the picture should be.');
        }

        return $isTooBig ? null : $bytes;
    }

    /**
     * Whether the bytes begin as a picture does: one of the four kinds the site copies, or an SVG, which it does
     * not copy and which is still somebody's picture. Nothing at all, a line of text, or a message in JSON or XML,
     * sent with the status of a good answer, is RSI saying something else than the picture.
     */
    private static function isPicture(string $bytes): bool
    {
        return str_starts_with($bytes, "\xFF\xD8\xFF")
            || str_starts_with($bytes, "\x89PNG\r\n\x1A\n")
            || str_starts_with($bytes, 'GIF87a')
            || str_starts_with($bytes, 'GIF89a')
            || (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP')
            || preg_match('~^(\xEF\xBB\xBF)?\s*(<\?xml\b[^>]*\?>\s*)?(<!--.*?-->\s*)*(<!doctype\s+svg\b[^>]*>\s*)?<svg[\s>]~is', substr($bytes, 0, 1024)) === 1;
    }

    /**
     * A page that says "please wait" or "not available" with the status of a good answer. It is no picture that
     * somebody uploaded and the site cannot read: it is RSI saying something else than the picture.
     */
    private static function isWebPage(Response $response, string $bytes): bool
    {
        return preg_match('~^(text/html|application/xhtml)~i', trim($response->header('Content-Type'))) === 1
            || preg_match('~^(\xEF\xBB\xBF)?\s*<(!doctype\s+html|html[\s>])~i', substr($bytes, 0, 256)) === 1;
    }
}
