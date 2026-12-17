<?php

namespace App\Services;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Ssr\Gateway;
use Inertia\Ssr\HttpGateway;
use Inertia\Ssr\Response;

/**
 * Keeps the rendered form of the pages that most visitors open first. Signed-out visitors all get the same page, so
 * when many arrive at once it is rendered once and not for each of them, which is most of the work a visit costs.
 * A stored page is given out only for exactly the same data, so a new kill is never held back.
 */
class RememberedRendering implements Gateway
{
    private const array PAGES = ['Home', 'Kills', 'Leaderboards'];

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

        $key = "rendered.{$page['component']}.{$page['props']['locale']}";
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
     * The address is part of the page's data. One with anything behind the "?" would only push out the page that
     * everybody asks for.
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
