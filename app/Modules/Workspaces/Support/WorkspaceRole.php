<?php

declare(strict_types=1);

namespace App\Modules\Workspaces\Support;

use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Symfony\Component\HttpFoundation\Response;

/**
 * The acting user's role in a workspace, and the two gates built on it:
 *   - admin: owners and admins (destructive or workspace-wide settings);
 *   - editor: owners, admins and members (normal tracker usage), i.e.
 *     everyone but guests.
 */
final class WorkspaceRole
{
    public static function of(Workspace $workspace): ?string
    {
        return WorkspaceMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', auth()->id())
            ->value('role');
    }

    public static function isAdmin(Workspace $workspace): bool
    {
        return in_array(self::of($workspace), ['owner', 'admin'], true);
    }

    public static function ensureAdmin(Workspace $workspace, string $message = 'Solo los administradores pueden hacer esto.'): void
    {
        abort_unless(self::isAdmin($workspace), Response::HTTP_FORBIDDEN, $message);
    }

    public static function ensureEditor(Workspace $workspace, string $message = 'Los invitados no pueden hacer esto.'): void
    {
        abort_unless(
            in_array(self::of($workspace), ['owner', 'admin', 'member'], true),
            Response::HTTP_FORBIDDEN,
            $message,
        );
    }
}
