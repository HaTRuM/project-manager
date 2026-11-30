<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Controllers;

use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Teams\Models\Team;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Staff comments from the web. `visibility` decides whether the client of
 * the issue's project sees it in the portal (default: internal).
 */
final class CommentWriteController
{
    public function store(Request $request, string $identifier): RedirectResponse
    {
        $issue = $this->resolve($identifier);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:10000'],
            'visibility' => ['nullable', Rule::in(['internal', 'client'])],
        ], [], ['body' => 'comentario', 'visibility' => 'visibilidad']);

        Comment::query()->create([
            'issue_id' => $issue->id,
            'user_id' => $request->user()->id,
            'body' => $data['body'],
            'visibility' => $data['visibility'] ?? 'internal',
        ]);

        return back();
    }

    private function resolve(string $identifier): Issue
    {
        if (preg_match('/^([A-Za-z]+)-(\d+)$/', $identifier, $m) !== 1) {
            throw new NotFoundHttpException;
        }
        $ws = app()->bound('current.workspace') ? app('current.workspace') : null;
        if (! $ws instanceof Workspace) {
            throw new NotFoundHttpException;
        }

        $team = Team::query()->where('workspace_id', $ws->id)->where('key', strtoupper($m[1]))->first();
        $issue = $team === null ? null : Issue::query()
            ->where('team_id', $team->id)
            ->where('number', (int) $m[2])
            ->first();

        return $issue ?? throw new NotFoundHttpException;
    }
}
