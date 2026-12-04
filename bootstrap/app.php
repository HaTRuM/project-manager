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
use Illuminate\Http\Request;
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

        // nginx hands requests straight to php-fpm, so X-Forwarded-* only
        // matters if a proxy on the host or private network is added. Trust
        // just the client IP and scheme from there; never Host/Port/Prefix,
        // which would let a caller rewrite generated URLs (OAuth discovery,
        // password-reset links).
        $middleware->trustProxies(
            at: [
                '127.0.0.1',
                '::1',
                '10.0.0.0/8',
                '172.16.0.0/12',
                '192.168.0.0/16',
            ],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Only answer for APP_URL's host (exactly, no subdomains). Laravel
        // skips this check in local and testing environments.
        $middleware->trustHosts(
            at: function (): array {
                $host = parse_url((string) config('app.url'), PHP_URL_HOST);

                return is_string($host) ? ['^'.preg_quote($host).'$'] : [];
            },
            subdomains: false,
        );

        // GitHub App webhook is signature-verified, not session-backed.
        $middleware->validateCsrfTokens(except: [
            'gh/webhook',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
