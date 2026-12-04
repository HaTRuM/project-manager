<?php

declare(strict_types=1);

namespace App\Modules\Projects\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Projects\Support\ProjectTrash;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Bring a trashed project back from the trash, with the issues and milestones that were trashed '
    .'together with it. `project` is its slug or name; only projects in the trash are searched. '
    .'Guests cannot do this.'
)]
class ProjectsRestore extends Tool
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

        [$project, $error] = $this->resolveProjectRef($workspace, $request->get('project'), trashed: true);
        if ($project === null) {
            return Response::error((string) $error);
        }

        app(ProjectTrash::class)->restore($project, auth()->id());

        return Response::json([
            'summary' => "Proyecto «{$project->name}» restaurado desde la papelera.",
            'project' => ['slug' => $project->slug, 'name' => $project->name, 'url' => '/projects/'.$project->slug],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Slug or name of the project in the trash.')->required(),
            'workspace_slug' => $schema->string(),
        ];
    }
}
