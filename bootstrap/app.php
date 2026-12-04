<?php

use App\Core\Http\Middleware\RequireWorkspace;
use App\Core\Http\Middleware\ResolveWorkspace;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ThrottlePasswordResetLinks;
use App\Modules\Clients\Http\Middleware\ConfineClientUsers;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('api')
                ->group(__DIR__.'/../routes/ai.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            // Ends other sessions (and remember-me cookies) once the
            // password changes.
            AuthenticateSession::class,
            ThrottlePasswordResetLinks::class,
            HandleAppearance::class,
            ConfineClientUsers::class,
            ResolveWorkspace::class,
            RequireWorkspace::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SecurityHeaders::class,
        ]);

        // TLS is terminated by a reverse proxy on the same host or private
        // network. Trust X-Forwarded-* only from there, so generated URLs
        // (OAuth/MCP discovery, Passport, Socialite) come out as https.
        $middleware->trustProxies(at: [
            '127.0.0.1',
            '::1',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
        ]);

        // GitHub App webhook is signature-verified, not session-backed.
        $middleware->validateCsrfTokens(except: [
            'gh/webhook',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
