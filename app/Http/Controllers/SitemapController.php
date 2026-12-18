<?php

namespace App\Http\Controllers;

use App\Services\Sitemap;
use Illuminate\Http\Response;

/**
 * The lists of addresses for search engines. Asked by their crawlers, not by people.
 */
class SitemapController extends Controller
{
    public function index(Sitemap $sitemap): Response
    {
        return $this->xml($sitemap->index());
    }

    /**
     * The route only lets the kinds of App\Services\Sitemap and a number through. A file that does not exist gets a
     * plain 404: no crawler reads an error page where it expected a list.
     */
    public function show(string $kind, string $number, Sitemap $sitemap): Response
    {
        $file = $sitemap->file($kind, (int) $number);

        if ($file === null) {
            return response('', 404)->header('Cache-Control', 'public, max-age=60');
        }

        return $this->xml($file);
    }

    /**
     * Caches in between may keep it as long as the site itself does.
     */
    private function xml(string $document): Response
    {
        return response($document)
            ->header('Content-Type', 'application/xml')
            ->header('Cache-Control', 'public, max-age='.(int) config('killboard.sitemap.cache_seconds'));
    }
}
