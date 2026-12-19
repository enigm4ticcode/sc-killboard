<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Security headers for every response, and "no-transform" so Cloudflare never injects scripts that the
 * policy would block. Global middleware (bootstrap/app.php), so error pages are covered too.
 */
class SecurityHeaders
{
    private const PERMISSIONS_POLICY = 'accelerometer=(), camera=(), display-capture=(), geolocation=(), gyroscope=(), '
        .'magnetometer=(), microphone=(), midi=(), payment=(), usb=()';

    /** The one site whose pictures stay where they are: Discord, for the picture of whoever is signed in. */
    private const DISCORD_PICTURES = 'https://cdn.discordapp.com';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'DENY',
            'Permissions-Policy' => self::PERMISSIONS_POLICY,
        ];

        if ($this->shouldSendContentSecurityPolicy($response)) {
            $headers['Content-Security-Policy'] = self::contentSecurityPolicy($request->isSecure());
        }

        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        $this->forbidTransformations($response);

        return $response;
    }

    public static function contentSecurityPolicy(bool $secure = false): string
    {
        $directives = [
            "default-src 'self'",
            "script-src 'self'",
            "style-src 'self'",
            // Vue's server-rendered markup sets style="" attributes; <style> elements stay forbidden.
            "style-src-attr 'unsafe-inline'",
            "img-src 'self' data: ".implode(' ', array_filter([self::ownPictures(), self::DISCORD_PICTURES])),
            "font-src 'self'",
            "connect-src 'self'",
            "manifest-src 'self'",
            "frame-src 'none'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ];

        if ($secure) {
            $directives[] = 'upgrade-insecure-requests';
        }

        return implode('; ', $directives);
    }

    /**
     * Where the site's own copies of pilots' pictures and organizations' emblems are served from: the scheme and
     * host of that address. RSI is not on the list, so no visitor's browser ever asks it for anything.
     */
    private static function ownPictures(): ?string
    {
        $address = parse_url((string) config('killboard.pictures.url'));

        if (! isset($address['scheme'], $address['host']) || ! in_array($address['scheme'], ['https', 'http'], true)
            || preg_match('/^[a-z0-9.-]+$/i', $address['host']) !== 1) {
            return null;
        }

        return "{$address['scheme']}://{$address['host']}".(isset($address['port']) ? ":{$address['port']}" : '');
    }

    private function forbidTransformations(Response $response): void
    {
        $headers = $response->headers;

        if ($headers->hasCacheControlDirective('no-transform')) {
            return;
        }

        $current = trim((string) $headers->get('Cache-Control', ''));
        $headers->set('Cache-Control', $current === '' ? 'no-transform' : $current.', no-transform');
    }

    private function shouldSendContentSecurityPolicy(Response $response): bool
    {
        if (Vite::isRunningHot()) {
            return false;
        }

        $exception = $response->exception ?? null;

        return ! (config('app.debug') && $exception !== null && ! $exception instanceof HttpExceptionInterface);
    }
}
