<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers\Portal;

use App\Modules\Clients\Support\PortalPresenter;
use App\Modules\Clients\Support\PortalScope;
use App\Modules\Issues\Models\Issue;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Product backlog as the client sees it: épicas (issues with children)
 * with their tasks, then loose tasks, in backlog order.
 */
final class PortalProjectController
{
    public function __invoke(string $slug): Response
    {
        $project = PortalScope::projects()->where('slug', $slug)->firstOrFail(['id', 'name', 'slug', 'color', 'icon', 'description', 'target_date']);

        $issues = PortalScope::issues()
            ->where('project_id', $project->id)
            ->with(['team' => fn ($q) => $q->withoutGlobalScopes(), 'workflowState'])
            ->orderBy('sort_order')
            ->orderBy('number')
            ->get();

        $ids = $issues->pluck('id')->all();
        $children = $issues->filter(fn (Issue $i) => $i->parent_issue_id !== null && in_array($i->parent_issue_id, $ids, true))
            ->groupBy('parent_issue_id');

        $epics = $issues->filter(fn (Issue $i) => $children->has($i->id));
        $loose = $issues->filter(fn (Issue $i) => ! $children->has($i->id)
            && ($i->parent_issue_id === null || ! in_array($i->parent_issue_id, $ids, true)));

        return Inertia::render('portal/Project', [
            'project' => [
                'slug' => $project->slug,
                'name' => $project->name,
                'color' => $project->color,
                'icon' => $project->icon,
                'description' => $project->description,
                'target_date' => $project->target_date?->toDateString(),
            ],
            'epics' => $epics->values()->map(fn (Issue $e): array => PortalPresenter::taskSummary($e) + [
                'delivery' => PortalPresenter::delivery($e),
                'children' => $children[$e->id]->values()->map(fn (Issue $c) => PortalPresenter::taskSummary($c)),
            ]),
            'tasks' => $loose->values()->map(fn (Issue $i) => PortalPresenter::taskSummary($i)),
        ]);
    }
}
