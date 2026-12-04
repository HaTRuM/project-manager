<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Support\StaffAccess;
use App\Modules\Clients\Support\Toast;
use App\Support\Auth\RevokeUserAccess;
use Illuminate\Http\RedirectResponse;

final class ClientContactController
{
    /**
     * Revokes a contact's portal access. The account is disabled rather
     * than deleted so their comments (cascade on users) stay.
     */
    public function destroy(int $client, int $user): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        $c = Client::query()->withoutGlobalScopes()->where('workspace_id', $ws->id)->findOrFail($client);
        StaffAccess::ensureAdmin($ws);

        $contact = User::query()->where('client_id', $c->id)->findOrFail($user);
        $contact->forceFill(['disabled_at' => now(), 'remember_token' => null])->save();
        RevokeUserAccess::for($contact);

        Toast::success('Acceso al portal revocado.');

        return back();
    }
}
