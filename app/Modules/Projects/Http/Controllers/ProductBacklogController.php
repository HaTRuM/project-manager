<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Cycles\Models\Cycle;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\WorkTree;
use App\Modules\Projects\Models\Project;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Product backlog of a project: épicas and historias (see WorkTree) with
 * their tasks, then loose tasks, in the team's manual order (sort_order). Open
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
            ->with(['team:id,key,color', 'workflowState:id,name,type,color', 'assignee:id,name', 'cycle:id,name,number', 'labels'])
            ->orderBy('sort_order')
            ->orderBy('number')
            ->get();

        $tree = new WorkTree($issues);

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
            'epics' => $this->groups($tree, $tree->roots())->map(fn (Issue $e) => $row($e) + [
                'area' => $tree->parent($e)?->title,
                'is_area' => $tree->isArea($e),
                // Historias inside an épica are listed after it, each with its own tasks.
                'children' => $tree->children($e)->filter(fn (Issue $c) => $tree->isTask($c))->values()->map($row),
                // The client sees the date of their épicas (Issue::isClientEpic).
                'client_sees_due_date' => $project->client_id !== null && $tree->children($e)->contains(fn (Issue $c) => $c->variant_label === null),
            ]),
            'tasks' => $tree->roots()->filter(fn (Issue $i) => $tree->isTask($i))->values()->map($row),
            'sprints' => Cycle::query()->whereIn('team_id', $teamIds)->whereNull('completed_at')
                ->where('ends_at', '>=', now()->startOfDay())
                ->orderBy('starts_at')->get(['id', 'team_id', 'name', 'number', 'starts_at', 'ends_at']),
        ]);
    }

    /**
     * Épicas and historias, each épica followed by its historias.
     *
     * @param  Collection<int, Issue>  $issues
     * @return Collection<int, Issue>
     */
    private function groups(WorkTree $tree, Collection $issues): Collection
    {
        return $issues->reject(fn (Issue $i) => $tree->isTask($i))
            ->flatMap(fn (Issue $i) => collect([$i])->concat($this->groups($tree, $tree->children($i))))->values();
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
