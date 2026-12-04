<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Client contacts may only use the portal and their own account settings.
 *
 * Fails closed: anything not explicitly allowed below is refused, so a new
 * staff route is never exposed to clients by accident. Runs before the
 * workspace middleware, because a client is not a workspace member and the
 * "no workspace yet" paths (onboarding, workspace creation, join requests,
 * tokens, OAuth consent) must not be reachable for them either.
 */
final class ConfineClientUsers
{
    /** @var list<string> */
    private const ALLOWED_PATHS = [
        'portal',
        'portal/*',
        'support/files/*', // the controller checks the file belongs to their client
        'review/media/*', // only media of deliveries shared with them, on their projects
        'logout',
        'settings/profile',
        'settings/security',
        'settings/password',
        'settings/appearance',
        'user/confirm-password',
        'user/confirmed-password-status',
        'user/two-factor-*',
        'user/confirmed-two-factor-authentication',
        'two-factor-challenge',
        'email/*',
        'up',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || $user->client_id === null) {
            return $next($request);
        }

        foreach (self::ALLOWED_PATHS as $pattern) {
            if ($request->is($pattern)) {
                return $next($request);
            }
        }

        if ($request->isMethod('GET') && ! $request->expectsJson()) {
            return redirect('/portal');
        }

        abort(Response::HTTP_FORBIDDEN);
    }
}
