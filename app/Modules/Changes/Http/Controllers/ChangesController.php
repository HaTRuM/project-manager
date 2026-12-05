<?php

declare(strict_types=1);

namespace App\Modules\Changes\Http\Controllers;

use App\Modules\Changes\Support\ChangeQueries;
use App\Modules\Integrations\Github\GithubAppService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Support\WorkspaceRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The change map: where the code moves and which open branches collide. */
final class ChangesController
{
    public function index(Request $request, GithubAppService $github): Response|RedirectResponse
    {
        $ws = app()->bound('current.workspace') ? app('current.workspace') : null;
        if (! $ws instanceof Workspace) {
            throw new NotFoundHttpException;
        }
        // Lists PRs and issues across every project: members only. Guests
        // keep the drawn-graphs map the sidebar used to open.
        if (! in_array(WorkspaceRole::of($ws), ['owner', 'admin', 'member'], true)) {
            return redirect('/map');
        }
        $days = in_array((int) $request->query('days'), [7, 30, 90], true) ? (int) $request->query('days') : 30;

        return Inertia::render('changes/Index', [
            'map' => ChangeQueries::map($ws, $days),
            'app_configured' => $github->isConfigured(),
            'is_admin' => WorkspaceRole::isAdmin($ws),
            // The old hand-drawn graphs stay reachable while any exists.
            'has_graphs' => DB::table('graphs')->where('workspace_id', $ws->id)->exists(),
        ]);
    }
}
