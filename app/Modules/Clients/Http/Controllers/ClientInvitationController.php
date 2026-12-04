<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Support\PortalAccess;
use App\Modules\Clients\Support\StaffAccess;
use App\Modules\Clients\Support\Toast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ClientInvitationController
{
    public function store(Request $request, int $client): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        $c = Client::query()->withoutGlobalScopes()->where('workspace_id', $ws->id)->findOrFail($client);
        StaffAccess::ensureAdmin($ws);

        $email = mb_strtolower((string) $request->validate(['email' => ['required', 'email', 'max:255']])['email']);

        PortalAccess::invite($ws, $c, $email, auth()->user());

        Toast::success("Invitación enviada a {$email}.");

        return back();
    }
}
