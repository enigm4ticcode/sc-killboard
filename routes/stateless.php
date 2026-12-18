<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\LiveController;
use App\Http\Controllers\ShipImageController;
use App\Http\Controllers\SitemapController;
use App\Services\Sitemap;
use Illuminate\Support\Facades\Route;

Route::get('/live', LiveController::class)->name('live');
Route::get('/ship-images/{file}', ShipImageController::class)->where('file', '[a-f0-9]{64}-(small|large)\.webp')->name('ship-images.show');

// Every file is at the top of the site: a list may only name addresses below the folder it is in itself.
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
Route::get('/sitemap-{kind}-{number}.xml', [SitemapController::class, 'show'])
    ->where(['kind' => implode('|', Sitemap::KINDS), 'number' => '[1-9][0-9]{0,5}'])->name('sitemap.file');

Route::get('/up', [HealthController::class, 'app'])->name('up');
Route::get('/up/db', [HealthController::class, 'database']);
Route::get('/up/ssr', [HealthController::class, 'ssr']);
Route::get('/up/backup', [HealthController::class, 'backup']);
