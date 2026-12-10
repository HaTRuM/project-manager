<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Middleware;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Support\PortalPreview;
use App\Modules\Clients\Support\Toast;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Portal routes: only client contacts of an active client. Binds the client
 * as `portal.client` for the portal controllers. Teammates get in only while
 * looking at the portal as a client (PortalPreview), and only to read.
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
            return $this->preview($request, $next);
        }

        $client = Client::query()->withoutGlobalScopes()->find($user->client_id);
        if ($client === null || $client->archived_at !== null || $user->disabled_at !== null) {
            abort(Response::HTTP_FORBIDDEN);
        }

        app()->instance('portal.client', $client);
        app()->instance('portal.viewer_id', (int) $user->id);

        return $next($request);
    }

    private function preview(Request $request, Closure $next): Response
    {
        $client = PortalPreview::client($request);
        if ($client === null) {
            PortalPreview::stop($request);

            return redirect('/issues');
        }
        if (! $request->isMethodSafe()) {
            Toast::warning('Estás viendo el portal como el cliente: aquí no puedes escribir ni decidir por él.');

            return back(fallback: '/portal');
        }

        $contact = PortalPreview::contact($client);
        app()->instance('portal.client', $client);
        app()->instance('portal.viewer_id', $contact?->id ?? 0);
        Inertia::share('portal_preview', [
            'client_id' => $client->id,
            'client_name' => $client->displayName(),
            'contact_name' => $contact?->name,
        ]);

        return $next($request);
    }
}
