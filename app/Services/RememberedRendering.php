<?php

namespace App\Services;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Ssr\Gateway;
use Inertia\Ssr\HttpGateway;
use Inertia\Ssr\Response;

/**
 * Keeps the rendered form of the pages that most visitors open: the front pages, and the page of every pilot, star
 * system and place, each address for itself. Signed-out visitors all get the same page, so when many arrive at once
 * it is rendered once and not for each of them, which is most of the work a visit costs.
 * A stored page is given out only for exactly the same data, so a new kill is never held back.
 *
 * There is no end to the addresses of pilots and places, and a page that nobody opens again would stay on the disk:
 * App\Console\Commands\PrunePageCache deletes what is past its time.
 */
class RememberedRendering implements Gateway
{
    private const array PAGES = ['Home', 'Kills', 'Leaderboards', 'PlayerShow', 'PlaceShow'];

    /** Not longer, because the page says how long ago things happened. The browser corrects that once it runs. */
    private const int SECONDS = 60;

    public function __construct(private readonly HttpGateway $gateway) {}

    /**
     * @param  array<string, mixed>  $page
     */
    public function dispatch(array $page, ?Request $request = null): ?Response
    {
        if (! self::isForEverybody($page)) {
            return $this->gateway->dispatch($page, $request);
        }

        $key = "rendered.{$page['component']}.{$page['props']['locale']}.".hash('xxh128', (string) $page['url']);
        $data = hash('xxh128', serialize($page));
        $known = self::cache()->get($key);

        if (is_array($known) && $known['data'] === $data) {
            return new Response($known['head'], $known['body']);
        }

        $rendered = $this->gateway->dispatch($page, $request);

        if ($rendered !== null) {
            self::cache()->put($key, ['data' => $data, 'head' => $rendered->head, 'body' => $rendered->body], self::SECONDS);
        }

        return $rendered;
    }

    /**
     * Every address has an entry of its own. One with anything behind the "?" gets none: there is no end to what
     * can stand there, and nearly nobody asks for the same twice.
     *
     * @param  array<string, mixed>  $page
     */
    private static function isForEverybody(array $page): bool
    {
        return in_array($page['component'], self::PAGES, true)
            && ($page['props']['auth'] ?? null) === null
            && isset($page['props']['locale'])
            && ! str_contains((string) $page['url'], '?');
    }

    private static function cache(): Repository
    {
        return Cache::store(config('killboard.cache_store'));
    }
}
