<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Support\PortalPreview;
use App\Modules\Clients\Support\StaffAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Starts and ends "ver como cliente". */
final class ClientPreviewController
{
    public function store(Request $request, int $client): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        StaffAccess::ensureCanManage($ws);
        $c = Client::query()->withoutGlobalScopes()->where('workspace_id', $ws->id)->findOrFail($client);
        abort_if($c->archived_at !== null, 409, 'Este cliente está archivado: no tiene portal.');

        PortalPreview::start($request, $c);

        return redirect()->route('portal.home');
    }

    public function destroy(Request $request, int $client): RedirectResponse
    {
        PortalPreview::stop($request);

        return redirect()->route('clients.show', $client);
    }
}
