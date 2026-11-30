<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\ClientInvitation;
use App\Modules\Clients\Notifications\ClientInvitationNotification;
use App\Modules\Clients\Support\StaffAccess;
use App\Modules\Clients\Support\Toast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ClientInvitationController
{
    private const TTL_DAYS = 7;

    public function store(Request $request, int $client): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        $c = Client::query()->withoutGlobalScopes()->where('workspace_id', $ws->id)->findOrFail($client);
        StaffAccess::ensureAdmin($ws);

        $email = mb_strtolower((string) $request->validate(['email' => ['required', 'email', 'max:255']])['email']);

        // An address that already has an account (staff or another client)
        // cannot become a portal contact: we never re-purpose accounts.
        if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Ya existe una cuenta con ese email; usa otra dirección para el acceso al portal.',
            ]);
        }

        $token = Str::random(48);
        ClientInvitation::query()->create([
            'client_id' => $c->id,
            'email' => $email,
            'token_hash' => ClientInvitation::hashToken($token),
            'invited_by_user_id' => auth()->id(),
            'expires_at' => now()->addDays(self::TTL_DAYS),
        ]);

        Notification::route('mail', $email)->notify(
            new ClientInvitationNotification($token, $c->displayName(), $ws->name, (string) auth()->user()?->name),
        );

        Toast::success("Invitación enviada a {$email}.");

        return back();
    }
}
