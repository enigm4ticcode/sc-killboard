<?php

namespace App\Services;

use App\Services\Rsi\Pace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Whether the game's live servers are up, as RSI's own status page says. The page is asked by a scheduled
 * job only; visitors read the last answer, and "unknown" when there is no recent one.
 */
class ServerStatus
{
    private const string KEY = 'server-status';

    private const string SYSTEM = 'Persistent Universe';

    /** Longer than the five minutes between two checks, so one missed check does not blank the answer. */
    private const int KEEP_SECONDS = 1200;

    public function __construct(private readonly Pace $pace) {}

    /**
     * Read through the pages' own cache, because the shared store may be the database.
     */
    public function current(): string
    {
        return Cache::store(config('killboard.cache_store'))
            ->remember('board.server-status', 60, fn (): string => (string) Cache::get(self::KEY, 'unknown'));
    }

    /**
     * The status page is RSI's too. During a break RSI asked for it is not asked either (App\Services\Rsi\Pace):
     * the last answer stays for a while, and after that the board says "unknown" until the break is over.
     */
    public function refresh(): void
    {
        if ($this->pace->pausedFor() > 0) {
            return;
        }

        $systems = Http::withUserAgent(config('killboard.user_agent'))
            ->timeout(config('killboard.rsi.timeout'))
            ->get(config('killboard.rsi.status_url'))
            ->throw()
            ->json('systems');

        $status = collect(is_array($systems) ? $systems : [])->firstWhere('name', self::SYSTEM)['status'] ?? null;

        Cache::put(self::KEY, $this->inOurWords($status), self::KEEP_SECONDS);
    }

    /**
     * RSI's words are the four we show. The others are what the software behind the page (cState) says
     * when it is not customised.
     */
    private function inOurWords(mixed $status): string
    {
        return match ($status) {
            'operational', 'ok' => 'operational',
            'degraded', 'partial', 'disrupted' => 'degraded',
            'maintenance' => 'maintenance',
            'outage', 'down' => 'outage',
            default => 'unknown',
        };
    }
}
