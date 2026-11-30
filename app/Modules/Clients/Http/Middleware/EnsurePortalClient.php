<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Middleware;

use App\Modules\Clients\Models\Client;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Portal routes: only client contacts of an active client. Binds the client
 * as `portal.client` for the portal controllers.
 */
final class EnsurePortalClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null) {
            return redirect('/login');
        }
        if ($user->client_id === null) {
            return redirect('/issues');
        }

        $client = Client::query()->withoutGlobalScopes()->find($user->client_id);
        if ($client === null || $client->archived_at !== null || $user->disabled_at !== null) {
            abort(Response::HTTP_FORBIDDEN);
        }

        app()->instance('portal.client', $client);

        return $next($request);
    }
}
