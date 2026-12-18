<?php

namespace App\Http\Controllers;

use App\Console\Commands\BackUpDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Ssr\HttpGateway;
use Throwable;

/**
 * Asked by the hosting platform, not by people. Answers one word; the reason of a failure goes to the log only.
 */
class HealthController extends Controller
{
    /**
     * The app starts and answers. Nothing else is checked, so a database problem does not make the platform
     * restart machines that are fine.
     */
    public function app(): Response
    {
        return $this->answer(true);
    }

    public function database(): Response
    {
        return $this->answer(rescue(fn (): bool => DB::select('select 1') !== [], false));
    }

    /**
     * Pages still work while this fails: the browser renders them.
     */
    public function ssr(HttpGateway $ssr): Response
    {
        try {
            $healthy = Http::connectTimeout(1)->timeout(1)->get($ssr->getProductionUrl('/health'))->successful();
        } catch (Throwable) {
            $healthy = false;
        }

        return $this->answer($healthy);
    }

    /**
     * Whether the database was copied off Fly within the last two hours. Asked by .github/workflows/backup-check.yml,
     * which sends the owner an e-mail when it was not.
     */
    public function backup(): Response
    {
        return $this->answer(rescue(
            fn (): bool => (int) Cache::get(BackUpDatabase::LAST_COPY) > now()->subHours(2)->getTimestamp(),
            false,
        ));
    }

    private function answer(bool $healthy): Response
    {
        return response($healthy ? 'ok' : 'unavailable', $healthy ? 200 : 503)
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('Cache-Control', 'no-store');
    }
}
