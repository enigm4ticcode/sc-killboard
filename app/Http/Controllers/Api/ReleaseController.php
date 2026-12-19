<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AppReleases;
use Illuminate\Http\JsonResponse;

class ReleaseController extends Controller
{
    /**
     * What an app needs to keep itself up to date, connected or not: the newest version, its installer and the
     * installer's SHA-256, and the oldest version that may still report kills. An app below that shows nothing but
     * the update. The download page is for when the app cannot install the update itself.
     */
    public function __invoke(AppReleases $releases): JsonResponse
    {
        $newest = $releases->newest();

        return response()->json([
            'version' => $newest['version'] ?? null,
            'url' => $newest['url'] ?? null,
            'sha256' => $newest['sha256'] ?? null,
            'minimum_version' => $releases->minimumVersion(),
            'page_url' => route('app'),
        ]);
    }
}
