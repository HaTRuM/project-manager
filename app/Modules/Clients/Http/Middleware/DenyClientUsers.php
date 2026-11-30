<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hard stop for endpoints a client contact must never use (MCP). Second
 * line of defence: clients cannot obtain tokens in the first place.
 */
final class DenyClientUsers
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->client_id !== null) {
            abort(Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
