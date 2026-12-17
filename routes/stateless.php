<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\LiveController;
use App\Http\Controllers\ShipImageController;
use Illuminate\Support\Facades\Route;

Route::get('/live', LiveController::class)->name('live');
Route::get('/ship-images/{file}', ShipImageController::class)->where('file', '[a-f0-9]{64}-(small|large)\.webp')->name('ship-images.show');

Route::get('/up', [HealthController::class, 'app'])->name('up');
Route::get('/up/db', [HealthController::class, 'database']);
Route::get('/up/ssr', [HealthController::class, 'ssr']);
Route::get('/up/backup', [HealthController::class, 'backup']);
