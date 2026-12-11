<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers\Portal;

use App\Modules\Clients\Support\PortalPresenter;
use App\Modules\Clients\Support\PortalScope;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\WorkTree;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The project as the client sees it: épicas with their historias, each with
 * its summary and progress; tasks stay folded inside (see WorkTree).
 */
final class PortalProjectController
{
    public function __invoke(string $slug): Response
    {
        $project = PortalScope::projects()->where('slug', $slug)->firstOrFail(['id', 'name', 'slug', 'color', 'icon', 'description', 'target_date']);

        $tree = PortalScope::tree($project->id);
        $tasks = fn (Collection $issues) => $issues->filter(fn (Issue $i) => $tree->isTask($i))->values()
            ->map(fn (Issue $i) => PortalPresenter::taskSummary($i));
        $stories = fn (Collection $issues) => $issues->filter(fn (Issue $i) => $tree->isStory($i))->values()
            ->map(fn (Issue $i) => PortalPresenter::group($tree, $i) + ['tasks' => $tasks($tree->children($i))]);

        return Inertia::render('portal/Project', [
            'project' => [
                'slug' => $project->slug,
                'name' => $project->name,
                'color' => $project->color,
                'icon' => $project->icon,
                'description' => $project->description,
                'target_date' => $project->target_date?->toDateString(),
                'progress' => WorkTree::progress($tree->leaves()),
            ],
            'areas' => $tree->areas()->map(fn (Issue $a): array => PortalPresenter::group($tree, $a) + [
                'stories' => $stories($tree->children($a)),
                'tasks' => $tasks($tree->children($a)),
            ]),
            // Straight under the project: historias without épica, and loose tasks.
            'stories' => $stories($tree->roots()),
            'tasks' => $tasks($tree->roots()),
        ]);
    }
}
