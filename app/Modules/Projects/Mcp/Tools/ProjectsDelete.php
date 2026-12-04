<?php

declare(strict_types=1);

namespace App\Modules\Projects\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\ProjectMilestone;
use App\Modules\Projects\Models\ProjectResource;
use App\Modules\Projects\Support\ProjectTrash;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Delete a project FOREVER. Only projects already in the trash qualify (use `projects-trash` first). '
    .'Irreversible: its milestones, resources, members and activity are erased; its issues stay in the '
    .'trash without a project. Workspace admins only. Two steps: a call without `confirm: true` deletes '
    .'NOTHING and returns exactly what would be erased — read it back to the user and ask; then call again '
    .'with the project slug and `confirm: true`.'
)]
class ProjectsDelete extends Tool
{
    use ResolvesProjectRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace, 'admin')) !== null) {
            return Response::error($refusal);
        }

        $reference = (string) $request->get('project', '');
        [$project, $error, $loose] = $this->resolveProjectRef($workspace, $reference, trashed: true);
        if ($project === null) {
            [$live] = $this->resolveProjectRef($workspace, $reference);
            if ($live !== null) {
                return Response::error("«{$live->name}» no está en la papelera. Muévelo primero con projects-trash; solo se borra para siempre desde la papelera.");
            }

            return Response::error((string) $error);
        }

        $milestones = ProjectMilestone::query()->withTrashed()->where('project_id', $project->id)->count();
        $resources = ProjectResource::query()->where('project_id', $project->id)->count();
        $issues = Issue::query()->withoutGlobalScopes()->where('project_id', $project->id)->count();
        $what = "«{$project->name}» ({$project->slug})";

        if ($loose || ! $this->confirmed($request->get('confirm'))) {
            return Response::error(
                "No se ha borrado nada. Se eliminaría PARA SIEMPRE el proyecto {$what}: {$milestones} hitos y "
                ."{$resources} recursos desaparecen; sus {$issues} tareas quedan en la papelera sin proyecto. No se puede deshacer. "
                ."Confírmalo con el usuario y repite con project: \"{$project->slug}\" y confirm: true."
            );
        }

        app(ProjectTrash::class)->forceDelete($project);

        return Response::json([
            'summary' => "Proyecto {$what} eliminado para siempre.",
            'project' => ['slug' => $project->slug, 'name' => $project->name, 'deleted' => true],
            'erased_milestones' => $milestones,
            'erased_resources' => $resources,
            'orphaned_issues' => $issues,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Slug (exact) or name of the project in the trash.')->required(),
            'confirm' => $schema->boolean()->description('true only after the user confirmed what a first call without it read back.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
