<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * Text from the address bar, which anybody can edit: an array, control characters or broken UTF-8 count as
 * "not given" instead of ending in a database error.
 */
trait ReadsQueryText
{
    private const int MAX_QUERY_TEXT = 100;

    private function text(Request $request, string $name): ?string
    {
        $value = $request->query($name);

        if (! is_string($value) || preg_match('/^[^\p{C}]+$/u', $value) !== 1) {
            return null;
        }

        $value = trim(mb_substr($value, 0, self::MAX_QUERY_TEXT));

        return $value === '' ? null : $value;
    }

    /**
     * Which kills a list shows: all of them mixed, or one side only.
     *
     * @return 'all'|'kills'|'losses'
     */
    private function side(Request $request): string
    {
        return match ($request->query('show')) {
            'kills' => 'kills',
            'losses' => 'losses',
            default => 'all',
        };
    }
}
