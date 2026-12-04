<?php

declare(strict_types=1);

namespace App\Modules\Projects\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\ProjectMilestone;
use App\Modules\Projects\Support\ProjectTrash;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Move a project to the trash together with all its issues and milestones (soft delete; '
    .'`projects-restore` brings the exact same set back). Two steps on purpose: a call without '
    .'`confirm: true` moves NOTHING and returns what would go (project, issue and milestone counts) — read '
    .'it back to the user and ask. Then call again with the project slug and `confirm: true`. A project '
    .'found only by loose name words is never trashed in that same call. Guests cannot do this.'
)]
class ProjectsTrash extends Tool
{
    use ResolvesProjectRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace, 'editor')) !== null) {
            return Response::error($refusal);
        }

        [$project, $error, $loose] = $this->resolveProjectRef($workspace, $request->get('project'));
        if ($project === null) {
            return Response::error((string) $error);
        }

        $issues = Issue::query()->withoutGlobalScopes()->where('project_id', $project->id)->whereNull('deleted_at')->count();
        $milestones = ProjectMilestone::query()->where('project_id', $project->id)->count();
        $what = "«{$project->name}» ({$project->slug}) con {$issues} tareas y {$milestones} hitos";

        if ($loose || ! $this->confirmed($request->get('confirm'))) {
            return Response::error(
                "No se ha movido nada. Se enviaría a la papelera el proyecto {$what}. "
                ."Confírmalo con el usuario y repite con project: \"{$project->slug}\" y confirm: true."
            );
        }

        app(ProjectTrash::class)->trash($project, auth()->id());

        return Response::json([
            'summary' => "Proyecto {$what} movido a la papelera. Se puede restaurar con projects-restore.",
            'project' => ['slug' => $project->slug, 'name' => $project->name, 'trashed' => true],
            'trashed_issues' => $issues,
            'trashed_milestones' => $milestones,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project slug (exact) or name.')->required(),
            'confirm' => $schema->boolean()->description('true only after the user confirmed what a first call without it read back.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
