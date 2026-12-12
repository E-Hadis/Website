<?php

declare(strict_types=1);

use App\Http\Controllers\HealthController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', function () {
    return response()
        ->json([
            'name' => 'e-hadis.net',
            'status' => 'skeleton',
        ])
        ->header('Cache-Control', 'private, no-store');
});

Route::prefix('_health')
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])
    ->group(function (): void {
        Route::get('/live', [HealthController::class, 'live'])->name('health.live');
        Route::get('/ready', [HealthController::class, 'ready'])->name('health.ready');
    });
