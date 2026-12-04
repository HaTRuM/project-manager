<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Caps reset-link requests (Fortify's POST forgot-password) per IP. Fortify
 * has no limiter option for that route, and patching the route object would
 * be lost under route:cache, so this runs in the web group instead.
 */
final class ThrottlePasswordResetLinks
{
    public const MAX_PER_MINUTE = 5;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('post') || ! $request->routeIs('password.email')) {
            return $next($request);
        }

        $key = 'forgot-password|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_MINUTE)) {
            throw ValidationException::withMessages(['email' => __('passwords.throttled')])
                ->status(Response::HTTP_TOO_MANY_REQUESTS);
        }

        RateLimiter::hit($key, 60);

        return $next($request);
    }
}
