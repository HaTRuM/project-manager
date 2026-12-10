<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\Request;

/**
 * "Ver como cliente": a teammate looks at a client's portal with their own
 * session. Nobody's identity changes: the session only remembers which
 * client is being looked at, the portal is read-only meanwhile, and access
 * is checked again on every request.
 */
final class PortalPreview
{
    private const KEY = 'portal_preview_client_id';

    public static function start(Request $request, Client $client): void
    {
        $request->session()->put(self::KEY, $client->id);
    }

    public static function stop(Request $request): void
    {
        $request->session()->forget(self::KEY);
    }

    /** The client being looked at, or null when there is none or access was lost. */
    public static function client(Request $request): ?Client
    {
        $id = $request->session()->get(self::KEY);
        $ws = app()->bound('current.workspace') ? app('current.workspace') : null;
        if ($id === null || ! $ws instanceof Workspace || $request->user()?->client_id !== null
            || ! in_array(StaffAccess::role($ws), ['owner', 'admin', 'member'], true)) {
            return null;
        }

        return Client::query()->withoutGlobalScopes()
            ->where('workspace_id', $ws->id)->whereNull('archived_at')->find($id);
    }

    /** Whose eyes we look through: the client's first contact, if they have one. */
    public static function contact(Client $client): ?User
    {
        return User::query()->where('client_id', $client->id)->whereNull('disabled_at')->orderBy('id')->first();
    }
}
