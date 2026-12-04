<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\ClientInvitation;
use App\Modules\Clients\Notifications\ClientInvitationNotification;
use App\Modules\Workspaces\Models\Workspace;
use App\Support\Auth\RevokeUserAccess;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Who gets into a client's portal: invitations by email and revoking a
 * contact. Shared by the web and the MCP tools; callers check the role
 * (owners and admins only).
 */
final class PortalAccess
{
    public const INVITATION_TTL_DAYS = 7;

    /**
     * An address that already has an account (staff or another client)
     * cannot become a portal contact: we never re-purpose accounts.
     */
    public static function ensureInvitable(string $email): void
    {
        if (User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Ya existe una cuenta con ese email; usa otra dirección para el acceso al portal.',
            ]);
        }
    }

    /** Creates the invitation and emails it. */
    public static function invite(Workspace $ws, Client $client, string $email, ?User $inviter): void
    {
        $email = mb_strtolower($email);
        self::ensureInvitable($email);

        $token = Str::random(48);
        ClientInvitation::query()->create([
            'client_id' => $client->id,
            'email' => $email,
            'token_hash' => ClientInvitation::hashToken($token),
            'invited_by_user_id' => $inviter?->id,
            'expires_at' => now()->addDays(self::INVITATION_TTL_DAYS),
        ]);

        Notification::route('mail', $email)->notify(
            new ClientInvitationNotification($token, $client->displayName(), $ws->name, (string) $inviter?->name),
        );
    }

    /**
     * Revokes a contact's portal access. The account is disabled rather
     * than deleted so their comments (cascade on users) stay.
     */
    public static function revoke(User $contact): void
    {
        $contact->forceFill(['disabled_at' => now(), 'remember_token' => null])->save();
        RevokeUserAccess::for($contact);
    }
}
