<?php

declare(strict_types=1);

use App\Http\Middleware\ApplyResponseDeliveryHeaders;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RejectZeroRttMutations;
use App\Http\Middleware\RequireAdminMfa;
use App\Http\Middleware\RequireVerifiedEmail;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SessionlessPublic;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);

        $middleware->append([
            RejectZeroRttMutations::class,
            ApplyResponseDeliveryHeaders::class,
            SecurityHeaders::class,
        ]);

        $middleware->alias([
            'sessionless.public' => SessionlessPublic::class,
            'verified.email' => RequireVerifiedEmail::class,
            'admin.mfa' => RequireAdminMfa::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->expectsJson(),
        );
    })->create();
