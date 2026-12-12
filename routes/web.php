<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\AdminMfaController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DeliverySmokeController;
use App\Http\Controllers\HealthController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

$sessionlessMiddleware = [
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    PreventRequestForgery::class,
];

Route::withoutMiddleware($sessionlessMiddleware)
    ->middleware('sessionless.public')
    ->group(function (): void {
        Route::get('/', function () {
            return response()
                ->json([
                    'name' => 'e-hadis.net',
                    'status' => 'skeleton',
                ])
                ->header('Cache-Control', 'private, no-store');
        });

        Route::prefix('_health')->group(function (): void {
            Route::get('/live', [HealthController::class, 'live'])->name('health.live');
            Route::get('/ready', [HealthController::class, 'ready'])->name('health.ready');
        });

        if (app()->environment(['local', 'testing'])) {
            Route::prefix('_test/delivery')->group(function (): void {
                Route::get('/cached/{id}', [DeliverySmokeController::class, 'cachedBytes'])->whereNumber('id');
                Route::get('/stream-html', [DeliverySmokeController::class, 'streamHtml']);
                Route::get('/stream-json', [DeliverySmokeController::class, 'streamJson']);
                Route::get('/ndjson', [DeliverySmokeController::class, 'ndjson']);
                Route::get('/sse', [DeliverySmokeController::class, 'sse']);
                Route::get('/media-range', [DeliverySmokeController::class, 'mediaRange']);
                Route::get('/no-body', [DeliverySmokeController::class, 'noBody']);
                Route::post('/zero-rtt', [DeliverySmokeController::class, 'zeroRttProbe']);
            });
        }
    });

Route::prefix('{locale}')
    ->where(['locale' => '[a-z]{2,3}'])
    ->group(function (): void {
        Route::post('/giris', [LoginController::class, 'store'])
            ->middleware('throttle:login')
            ->name('auth.login');

        Route::post('/cikis', [LoginController::class, 'destroy'])
            ->name('auth.logout');

        Route::post('/eposta-dogrula/{id}/{hash}', [EmailVerificationController::class, 'verify'])
            ->whereNumber('id')
            ->name('auth.verify-email');

        Route::post('/yonetim/mfa/kur', [AdminMfaController::class, 'enroll'])
            ->middleware('verified.email')
            ->name('auth.admin-mfa.enroll');

        Route::post('/yonetim/mfa/dogrula', [AdminMfaController::class, 'verify'])
            ->middleware('verified.email')
            ->name('auth.admin-mfa.verify');
    });
