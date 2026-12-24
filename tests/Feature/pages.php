<?php

use App\Models\Kill;
use App\Models\Organization;
use App\Models\Ship;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/*
| Every kind of page that shows, counts or finds kills, for the tests of kills that must leave no trace on any of them.
| The pilots are Sample_Vex, Test-Maru and Nyx, and one kill was at Ruin Station in Pyro.
*/

/**
 * @return list<string>
 */
function pagesWithKills(Kill $kill, Organization $ofVex, Organization $ofMaru, Ship $lost, Ship $flown): array
{
    return [
        '/', '/kills', '/kills?system=Pyro', '/kills?system=Stanton', "/kills/{$kill->id}", '/leaderboards', '/leaderboards?kills=confirmed',
        '/players/Sample_Vex', '/players/Sample_Vex?show=kills', '/players/Sample_Vex?show=losses', '/players/Test-Maru', '/players/Test-Maru?show=losses', '/players/Nyx',
        route('organizations.show', $ofVex, absolute: false), route('organizations.show', [$ofMaru, 'show' => 'losses'], absolute: false), "/ships/{$lost->class_name}", "/ships/{$flown->class_name}?show=kills",
        '/systems/Stanton', '/systems/Stanton/Daymar', '/systems/Pyro', '/systems/Pyro/Ruin Station', '/search?q=Pyro', '/search?q=Vex', '/search/suggestions?q=Ruin', '/live',
        '/sitemap.xml', '/sitemap-places-1.xml',
    ];
}

/**
 * What everybody sees on all of these pages, by address: the answer, and what it was made of. The label on the page of
 * a banned pilot is left out, because without a ban nothing is like it.
 *
 * @return array<string, array{int, mixed}>
 */
function everyPage(bool $isBuiltAnew = true): array
{
    if ($isBuiltAnew) {
        Cache::flush();
        Cache::store(config('killboard.cache_store'))->flush();
    }

    return collect(test()->pages)->mapWithKeys(function (string $address): array {
        $answer = test()->get($address);
        $page = $answer->original instanceof View ? json_decode(json_encode($answer->original->getData()['page']['props']), true) : $answer->getContent();

        return [$address => [$answer->status(), $answer->status() === 200 ? (is_array($page) ? Arr::except($page, 'ban') : $page) : null]];
    })->all();
}
