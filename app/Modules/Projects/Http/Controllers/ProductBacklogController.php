<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Cycles\Models\Cycle;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Product backlog of a project: épicas (issues with children) with their
 * tasks, then loose tasks, in the team's manual order (sort_order). Open
 * work only; finished tasks drop out.
 */
final class ProductBacklogController
{
    public function show(string $slug): Response
    {
        $project = $this->project($slug);

        $issues = Issue::query()
            ->where('project_id', $project->id)
            ->whereNull('archived_at')
            ->whereHas('workflowState', fn ($q) => $q->whereNotIn('type', ['completed', 'canceled']))
            ->with(['team:id,key,color', 'workflowState:id,name,type,color', 'assignee:id,name', 'cycle:id,name,number'])
            ->orderBy('sort_order')
            ->orderBy('number')
            ->get();

        $ids = $issues->pluck('id')->all();
        $children = $issues->filter(fn (Issue $i) => $i->parent_issue_id !== null && in_array($i->parent_issue_id, $ids, true))
            ->groupBy('parent_issue_id');

        $row = fn (Issue $i): array => [
            'id' => $i->id,
            'identifier' => $i->identifier(),
            'title' => $i->title,
            'priority' => (int) ($i->priority?->value ?? $i->priority ?? 0),
            'estimate' => $i->estimate,
            'state' => $i->workflowState?->only(['name', 'type', 'color']),
            'assignee' => $i->assignee?->name,
            'cycle' => $i->cycle ? ['id' => $i->cycle->id, 'name' => $i->cycle->name] : null,
            'team_key' => $i->team?->key,
            'due_date' => $i->due_date?->toDateString(),
        ];

        $teamIds = $issues->pluck('team_id')->unique()->values();

        return Inertia::render('projects/Backlog', [
            'project' => ['id' => $project->id, 'slug' => $project->slug, 'name' => $project->name, 'color' => $project->color],
            'epics' => $issues->filter(fn (Issue $i) => $children->has($i->id))->values()
                ->map(fn (Issue $e) => $row($e) + [
                    'children' => $children[$e->id]->values()->map($row),
                    // The client sees the date of their épicas (Issue::isClientEpic).
                    'client_sees_due_date' => $project->client_id !== null && $children[$e->id]->contains(fn (Issue $c) => $c->variant_label === null),
                ]),
            'tasks' => $issues->filter(fn (Issue $i) => ! $children->has($i->id)
                && ($i->parent_issue_id === null || ! in_array($i->parent_issue_id, $ids, true)))
                ->values()->map($row),
            'sprints' => Cycle::query()->whereIn('team_id', $teamIds)->whereNull('completed_at')
                ->where('ends_at', '>=', now()->startOfDay())
                ->orderBy('starts_at')->get(['id', 'team_id', 'name', 'number', 'starts_at', 'ends_at']),
        ]);
    }

    /** Sets sort_order following the given ids; ids outside the project are ignored. */
    public function reorder(Request $request, string $slug): RedirectResponse
    {
        $project = $this->project($slug);
        $ids = array_map('intval', (array) $request->validate([
            'issue_ids' => ['required', 'array'],
            'issue_ids.*' => ['integer'],
        ])['issue_ids']);

        $owned = Issue::query()->where('project_id', $project->id)->whereIn('id', $ids)->pluck('id')->all();

        DB::transaction(function () use ($ids, $owned): void {
            $pos = 0;
            foreach ($ids as $id) {
                if (in_array($id, $owned, true)) {
                    Issue::query()->whereKey($id)->update(['sort_order' => ++$pos * 1000]);
                }
            }
        });

        return back();
    }

    private function project(string $slug): Project
    {
        $ws = app()->bound('current.workspace') ? app('current.workspace') : null;
        if (! $ws instanceof Workspace) {
            throw new NotFoundHttpException;
        }

        return Project::query()->where('workspace_id', $ws->id)->where('slug', $slug)->firstOrFail();
    }
}
