<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The visitor's network address. X-Forwarded-For is never used: a client can write its first entry, so a
 * rate limit keyed on it could be dodged. Fly-Client-IP is set by Fly's proxy; CF-Connecting-IP is believed
 * only when the connection to Fly came from Cloudflare.
 */
final class ClientIp
{
    public static function of(Request $request): string
    {
        $peer = self::address($request->headers->get('Fly-Client-IP'));

        if ($peer === null || ! self::isBehindFly()) {
            return (string) $request->server->get('REMOTE_ADDR', '');
        }

        $visitor = self::address($request->headers->get('CF-Connecting-IP'));

        if ($visitor !== null && IpUtils::checkIp($peer, (array) config('cloudflare.ranges', []))) {
            return $visitor;
        }

        return $peer;
    }

    /**
     * What rate limits count per client. An IPv6 customer usually owns a whole /64, so those are grouped.
     */
    public static function rateLimitKey(Request $request): string
    {
        $ip = self::of($request);

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return bin2hex(substr((string) inet_pton($ip), 0, 8)).'::/64';
        }

        return $ip;
    }

    private static function isBehindFly(): bool
    {
        return (bool) config('cloudflare.behind_fly', false);
    }

    private static function address(?string $value): ?string
    {
        $value = trim((string) $value);

        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }
}
