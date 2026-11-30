<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Current workspace + role checks for the staff-side client screens.
 */
final class StaffAccess
{
    public static function workspace(): Workspace
    {
        $ws = app()->bound('current.workspace') ? app('current.workspace') : null;
        if (! $ws instanceof Workspace) {
            throw new NotFoundHttpException;
        }

        return $ws;
    }

    public static function role(Workspace $workspace): ?string
    {
        return WorkspaceMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', auth()->id())
            ->value('role');
    }

    /** Owners, admins and members manage clients; guests only look. */
    public static function ensureCanManage(Workspace $workspace): void
    {
        abort_unless(
            in_array(self::role($workspace), ['owner', 'admin', 'member'], true),
            Response::HTTP_FORBIDDEN,
        );
    }

    /** Inviting outsiders into the portal is for owners and admins. */
    public static function ensureAdmin(Workspace $workspace): void
    {
        abort_unless(
            in_array(self::role($workspace), ['owner', 'admin'], true),
            Response::HTTP_FORBIDDEN,
        );
    }
}
