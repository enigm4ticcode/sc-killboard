<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uses the language the visitor picked (a cookie), else the best match for the browser's languages.
 */
class SetLocale
{
    public const COOKIE = 'locale';

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale($this->chosen($request) ?? $this->detected($request) ?? config('app.fallback_locale'));

        return $next($request);
    }

    private function chosen(Request $request): ?string
    {
        $locale = $request->cookie(self::COOKIE);

        return is_string($locale) && array_key_exists($locale, config('killboard.locales')) ? $locale : null;
    }

    private function detected(Request $request): ?string
    {
        foreach ($request->getLanguages() as $language) {
            $language = str_replace('_', '-', $language);

            if (str_starts_with($language, 'zh')) {
                return preg_match('/TW|HK|MO|Hant/i', $language) === 1 ? 'zh-TW' : 'zh-CN';
            }

            $code = strtolower(explode('-', $language)[0]);

            if (array_key_exists($code, config('killboard.locales'))) {
                return $code;
            }
        }

        return null;
    }
}
