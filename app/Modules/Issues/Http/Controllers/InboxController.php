<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Controllers;

use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\InboxFeed;
use App\Modules\Teams\Models\Team;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Derived "inbox" feed.
 *
 * The data model has no notifications table yet, so the feed is computed
 * from existing rows: issues where the user is creator/assignee, recent
 * comments on those issues, and projects where they are the lead.
 *
 * Each entry has a `kind` (assigned | created | commented | project_update)
 * and an `occurred_at` timestamp the frontend uses for the timeline.
 */
final class InboxController
{
    public function index(Request $request): Response
    {
        $userId = (int) $request->user()?->getKey();
        $workspace = app()->bound('current.workspace') ? app('current.workspace') : null;

        if ($userId === 0 || ! $workspace instanceof Workspace) {
            return Inertia::render('inbox/Index', [
                'feed' => [],
                'counts' => ['total' => 0, 'assigned' => 0, 'comments' => 0],
            ]);
        }

        $feed = app(InboxFeed::class);
        $preview = $this->buildPreview($request->query('preview'), $workspace);
        if ($preview !== null) {
            // Opening an entry reads it.
            $feed->markRead($request->user(), $workspace, Issue::query()->find($preview['id']));
        }

        $entries = collect($feed->for($request->user(), $workspace))->map(fn (array $e): array => [
            'kind' => $e['kind'],
            'occurred_at' => $e['occurred_at']->toIso8601String(),
            'issue' => $this->issuePayload($e['issue']),
            'actor' => $e['actor'] ? ['id' => $e['actor']->id, 'name' => $e['actor']->name, 'email' => $e['actor']->email] : null,
            'summary' => $e['summary'],
            'snippet' => $e['snippet'],
            'count' => $e['count'],
            'unread' => $e['unread'],
            'waiting_reply' => $e['waiting_reply'],
        ])->all();

        return Inertia::render('inbox/Index', [
            'feed' => $entries,
            'counts' => [
                'total' => count($entries),
                'unread' => count(array_filter($entries, fn (array $e): bool => $e['unread'])),
            ],
            'preview' => $preview,
        ]);
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        $workspace = app()->bound('current.workspace') ? app('current.workspace') : null;
        if ($workspace instanceof Workspace) {
            app(InboxFeed::class)->markRead($request->user(), $workspace);
        }

        return back();
    }

    /**
     * Resolve the issue picked by `?preview=LAM-275` and return a
     * compact payload the inbox right rail can render without leaving
     * /inbox. Returns null when no preview is requested or the issue
     * cannot be reached from this workspace.
     */
    private function buildPreview(mixed $identifier, Workspace $workspace): ?array
    {
        if (! is_string($identifier) || $identifier === '') {
            return null;
        }
        if (preg_match('/^([A-Za-z]+)-(\d+)$/', $identifier, $m) !== 1) {
            return null;
        }
        $team = Team::query()
            ->where('workspace_id', $workspace->id)
            ->where('key', strtoupper($m[1]))
            ->first();
        if ($team === null) {
            return null;
        }
        $issue = Issue::query()
            ->where('team_id', $team->id)
            ->where('number', (int) $m[2])
            ->with([
                'workflowState:id,name,type,color,position',
                'assignee:id,name,email',
                'creator:id,name,email',
                'project:id,name,slug,color,icon',
                'labels:id,name,color',
            ])
            ->first();
        if ($issue === null) {
            return null;
        }

        $description = $issue->description;
        if ($description !== null && mb_strlen($description) > 8000) {
            $description = mb_substr($description, 0, 8000)."\n\n…(truncated)";
        }

        $comments = Comment::query()
            ->where('issue_id', $issue->id)
            ->with('user:id,name,email')
            ->orderBy('created_at')
            ->limit(20)
            ->get()
            ->map(fn (Comment $c): array => [
                'id' => $c->id,
                'body' => $c->body,
                'user' => $c->user ? [
                    'name' => $c->user->name,
                    'email' => $c->user->email,
                ] : null,
                'created_at' => $c->created_at?->toIso8601String(),
            ])
            ->all();

        return [
            'id' => $issue->id,
            'identifier' => $team->key.'-'.$issue->number,
            'title' => $issue->title,
            'description' => $description,
            'priority' => (int) ($issue->priority?->value ?? 0),
            'state' => $issue->workflowState ? [
                'name' => $issue->workflowState->name,
                'type' => $issue->workflowState->type,
                'color' => $issue->workflowState->color,
            ] : null,
            'assignee' => $issue->assignee ? [
                'id' => $issue->assignee->id,
                'name' => $issue->assignee->name,
                'email' => $issue->assignee->email,
            ] : null,
            'creator' => $issue->creator ? [
                'id' => $issue->creator->id,
                'name' => $issue->creator->name,
                'email' => $issue->creator->email,
            ] : null,
            'project' => $issue->project ? [
                'name' => $issue->project->name,
                'slug' => $issue->project->slug,
                'color' => $issue->project->color,
                'icon' => $issue->project->icon,
            ] : null,
            'labels' => $issue->labels->map(fn ($l) => [
                'id' => $l->id,
                'name' => $l->name,
                'color' => $l->color,
            ])->all(),
            'comments' => $comments,
            'team' => [
                'key' => $team->key,
                'name' => $team->name,
                'color' => $team->color,
            ],
            'updated_at' => $issue->updated_at?->toIso8601String(),
            'created_at' => $issue->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function issuePayload(Issue $issue): array
    {
        return [
            'id' => $issue->id,
            'identifier' => ($issue->team?->key ?? '?').'-'.$issue->number,
            'title' => $issue->title,
            'priority' => (int) ($issue->priority?->value ?? 0),
            'state' => $issue->workflowState ? [
                'name' => $issue->workflowState->name,
                'type' => $issue->workflowState->type,
                'color' => $issue->workflowState->color,
            ] : null,
            'team' => $issue->team ? [
                'key' => $issue->team->key,
                'name' => $issue->team->name,
                'color' => $issue->team->color,
            ] : null,
        ];
    }
}
