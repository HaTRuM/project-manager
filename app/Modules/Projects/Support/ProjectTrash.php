<?php

declare(strict_types=1);

namespace App\Modules\Projects\Support;

use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\ProjectActivity;
use App\Modules\Projects\Models\ProjectMilestone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Trash, restore and permanent deletion of a project, shared by the web
 * controller and the MCP tools so both paths cascade the same way.
 *
 * Trashing stamps the project, its live issues and its live milestones with
 * the same deleted_at, so restore() brings back exactly that set even if
 * other items were soft-deleted independently later.
 */
final class ProjectTrash
{
    public function trash(Project $project, ?int $actorId): void
    {
        $now = now();

        DB::transaction(function () use ($project, $now, $actorId): void {
            Issue::query()
                ->where('project_id', $project->id)
                ->whereNull('deleted_at')
                ->update(['deleted_at' => $now]);

            ProjectMilestone::query()
                ->where('project_id', $project->id)
                ->whereNull('deleted_at')
                ->update(['deleted_at' => $now]);

            ProjectActivity::create([
                'project_id' => $project->id,
                'actor_user_id' => $actorId,
                'kind' => 'trashed',
                'payload' => null,
                'occurred_at' => $now,
            ]);

            $project->deleted_at = $now;
            $project->save();
        });
    }

    public function restore(Project $project, ?int $actorId): void
    {
        if ($project->deleted_at === null) {
            return;
        }

        $deletedAt = Carbon::parse($project->deleted_at);
        // Match the cascade done at trash time. ±1 second tolerance covers
        // the (tiny) window where update() and save() may differ by ms.
        $from = $deletedAt->copy()->subSecond();
        $to = $deletedAt->copy()->addSecond();

        DB::transaction(function () use ($project, $from, $to, $actorId): void {
            Issue::query()
                ->withoutGlobalScopes()
                ->where('project_id', $project->id)
                ->whereBetween('deleted_at', [$from, $to])
                ->update(['deleted_at' => null]);

            // withTrashed: the soft-delete scope would otherwise hide exactly
            // the rows we are looking for.
            ProjectMilestone::query()
                ->withTrashed()
                ->where('project_id', $project->id)
                ->whereBetween('deleted_at', [$from, $to])
                ->update(['deleted_at' => null]);

            ProjectActivity::create([
                'project_id' => $project->id,
                'actor_user_id' => $actorId,
                'kind' => 'restored',
                'payload' => null,
                'occurred_at' => now(),
            ]);

            $project->deleted_at = null;
            $project->save();
        });
    }

    /**
     * Permanently delete a trashed project. Milestones, resources, members,
     * activity and label/initiative links go with it (FK cascade); its
     * issues stay in the trash without a project.
     */
    public function forceDelete(Project $project): void
    {
        DB::transaction(fn () => $project->forceDelete());
    }
}
