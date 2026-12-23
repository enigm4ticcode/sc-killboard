<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request of the Windows app through only when the PC that was connected has signed it. The app makes a key
 * pair on the PC when it is connected and keeps the secret half there; the public half came with the request to
 * connect and stays with the token. A token that gets out, from a log or on the way, is then worth nothing without
 * that PC, and nobody on the way can change a request.
 *
 * This does not prove that a kill happened: the owner of the PC has the key. KillMerger and Standings deal with that.
 *
 * A copy of a whole request can be sent again as it is. That does nothing: the site ignores a kill it already has.
 * A PC that was connected by a version of the app from before requests were signed has no key and is let through,
 * except where ALWAYS says otherwise. No new one can be connected without a key.
 */
class VerifyAppSignature
{
    public const string HEADER = 'X-Killboard-Signature';

    private const string MAY_PASS = 'old-apps-pass';

    /** For what cannot be undone: a PC without a key is refused too. */
    public const string ALWAYS = self::class.':refused';

    /**
     * @param  Closure(Request): (Response)  $next
     * @param  string  $unsigned  what happens to a request of a PC without a key
     */
    public function handle(Request $request, Closure $next, string $unsigned = self::MAY_PASS): Response
    {
        $token = $request->user()?->currentAccessToken();
        $key = $token instanceof PersonalAccessToken ? $token->public_key : null;

        if ($key === null ? $unsigned !== self::MAY_PASS : ! self::isSignedWith($key, $request)) {
            return response()->json([
                'error' => 'not_signed',
                'message' => 'This request was not signed by the PC that was connected. Connect this PC again.',
            ], 401);
        }

        return $next($request);
    }

    /**
     * What the app signs: which request it is and, through the hash, every byte of its body.
     */
    public static function signedText(string $method, string $path, string $body): string
    {
        return implode("\n", ['sc-killboard-app-v1', strtoupper($method), $path, hash('sha256', $body)]);
    }

    private static function isSignedWith(string $key, Request $request): bool
    {
        $signature = base64_decode((string) $request->header(self::HEADER), true);
        $key = base64_decode($key, true);

        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || $key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached(
            $signature, self::signedText($request->method(), $request->getPathInfo(), $request->getContent()), $key,
        );
    }
}
