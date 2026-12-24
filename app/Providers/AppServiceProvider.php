<?php

namespace App\Providers;

use App\Http\Middleware\StartSessionWhenNeeded;
use App\Services\Kills\ProtectedPilots;
use App\Services\RememberedRendering;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Ssr\Gateway;
use Inertia\Ssr\HttpGateway;
use Inertia\Ssr\SsrErrorType;
use Inertia\Ssr\SsrRenderFailed;
use Laravel\Nightwatch\Facades\Nightwatch;
use Laravel\Nightwatch\Records\OutgoingRequest;
use Laravel\Nightwatch\Records\Request as RecordedRequest;
use Symfony\Component\HttpFoundation\HeaderBag;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Cache key that is present while server-side rendering is paused.
     */
    public const SSR_PAUSED = 'site.ssr-paused';

    /**
     * How long server-side rendering stays off after the SSR server stalled.
     */
    public const SSR_PAUSE_SECONDS = 30;

    /**
     * A call to the SSR server that fails after at least this long counts as a stall (a server that is
     * simply down refuses the connection within a millisecond, and a render takes a few hundredths of a second).
     */
    public const SSR_STALL_MILLISECONDS = 500;

    /**
     * When the current call to the SSR server started (milliseconds).
     */
    private ?int $ssrCallStartedAt = null;

    public function register(): void
    {
        $this->app->bind(Gateway::class, RememberedRendering::class);

        // One for each request and each job: Octane and the queue worker let go of it afterwards.
        $this->app->scoped(ProtectedPilots::class);

        // Built the way the framework builds the session middleware it replaces (SessionServiceProvider).
        $this->app->singleton(StartSessionWhenNeeded::class, fn (Application $app): StartSessionWhenNeeded => new StartSessionWhenNeeded(
            $app->make(SessionManager::class),
            fn (): CacheFactory => $app->make(CacheFactory::class),
        ));
    }

    public function boot(): void
    {
        // A page that forgets to load a relation up front fails in tests instead of slowing down the live site.
        Model::preventLazyLoading(! $this->app->isProduction());

        $this->pauseSsrWhileItStalls();
        $this->watchSsrFailures();
        $this->keepVisitorsOutOfTheRecordings();
    }

    /**
     * Nightwatch sends its recordings to another company, once a NIGHTWATCH_TOKEN is set. Who visited the site is
     * nothing it needs: names, network addresses (some headers hold them too), and what stands behind the "?" of an
     * address, such as a search or the code of a sign-in. Of an address at Discord nothing is left: the secret of a
     * webhook is in its path. The privacy page has to name the service before it is used.
     */
    private function keepVisitorsOutOfTheRecordings(): void
    {
        Nightwatch::user(fn (): array => []);

        Nightwatch::redactRequests(function (RecordedRequest $request): void {
            $request->ip = '';
            $request->url = Str::before($request->url, '?');
            $request->headers = new HeaderBag;
        });

        Nightwatch::redactOutgoingRequests(function (OutgoingRequest $request): void {
            $request->url = parse_url($request->url, PHP_URL_HOST) === 'discord.com' ? 'https://discord.com/' : Str::before($request->url, '?');
        });
    }

    /**
     * A stalled SSR server (the process is alive and accepts the connection but does not answer) makes a
     * page view wait for the whole timeout before the page is sent for client-side rendering. Nothing in
     * Inertia remembers that, so every view would wait, and a handful of visitors would occupy all PHP
     * workers. After one such failure the SSR server is therefore left alone for SSR_PAUSE_SECONDS: pages go
     * out at once and the browser renders them. A server that is down is not affected: its refusal is
     * immediate, and rendering resumes the moment it is back.
     */
    private function pauseSsrWhileItStalls(): void
    {
        $gateway = $this->app->make(HttpGateway::class);

        // This closure replaces the gateway's own look at the switch in the configuration, so it has to include it.
        $gateway->disable(static fn (): bool => ! config('inertia.ssr.enabled', true) || self::cache()->has(self::SSR_PAUSED));

        $gateway->configureRequestUsing(function (PendingRequest $request): PendingRequest {
            $this->ssrCallStartedAt = now()->getTimestampMs();

            return $request;
        });
    }

    /**
     * When the SSR server is down or fails, Inertia silently falls back to client-side rendering. Visitors
     * still get the page, so the only trace is a warning: at most one per error type every five minutes.
     */
    private function watchSsrFailures(): void
    {
        Event::listen(function (SsrRenderFailed $event): void {
            if ($this->ssrStalled($event)) {
                self::cache()->put(self::SSR_PAUSED, true, self::SSR_PAUSE_SECONDS);
            }

            if (self::cache()->add("site.ssr-failure-logged.{$event->type->value}", true, 300)) {
                Log::warning('Inertia SSR failed; the page was rendered client-side.', $event->toArray());
            }
        });
    }

    private function ssrStalled(SsrRenderFailed $event): bool
    {
        return $event->type === SsrErrorType::Connection
            && $this->ssrCallStartedAt !== null
            && now()->getTimestampMs() - $this->ssrCallStartedAt >= self::SSR_STALL_MILLISECONDS;
    }

    /**
     * The cache on the machine itself: the SSR server runs there too, and every page view looks at the pause.
     */
    private static function cache(): Repository
    {
        return Cache::store(config('killboard.cache_store'));
    }
}
