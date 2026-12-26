<?php
use Illuminate\Support\Facades\Route;

// İş görselinin runner yolu (16.11.2026): yalnız ajan API'sinin verdiği kısa ömürlü imzayla; imzasız istek 404
// (App\Services\TodoImages). Rota baytları akıtır (runner curl -s yönlendirme izlemez). SPA catch-all'dan ÖNCE kayıtlı
// olmalı. Oturum/çerez açmaz.
Route::get('/storage/{path}', \App\Http\Controllers\StorageFileController::class)
    ->where('path', '.*')
    ->withoutMiddleware('web')
    ->middleware('throttle:gorsel-imzali');

// Gömülebilir portal (26.10.2026, docs/PORTAL-WIDGET.md): yalnız portalın izinli kökenleri çerçeveye alabilir. Oturum
// açmaz: üçüncü taraf çerçevede çerez işe yaramaz, portal API'si de oturumsuzdur. SPA catch-all'dan ÖNCE kayıtlı olmalı.
Route::get('/embed/portal/{clientKey}/{portalToken}', \App\Http\Controllers\PortalEmbedController::class)
    ->where(['clientKey' => '[A-Za-z0-9_]+', 'portalToken' => '[A-Za-z0-9_]+'])
    ->withoutMiddleware('web');

// SPA catch-all: GET only, excludes /api paths
Route::get('/{any}', function () {
    return view('app');
})->where('any', '(?!api(/|$)).*');
