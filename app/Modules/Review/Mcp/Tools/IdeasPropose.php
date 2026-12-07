<?php

declare(strict_types=1);

namespace App\Modules\Review\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Projects\Models\Project;
use App\Modules\Review\Support\Ideas;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Propose a new idea for a project; a person decides in "Para decidir" whether it enters as a task '
    .'(goes to Pendiente), as a user story (goes to the Backlog) or is discarded. Use this instead of '
    .'issues-create for anything nobody asked for. Read ideas-list first: do not repeat pending, '
    .'accepted or discarded ideas. At most '.Ideas::MAX_PENDING.' pending ideas per project.'
)]
class IdeasPropose extends Tool
{
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace)) !== null) {
            return Response::error($refusal);
        }
        $title = trim((string) $request->get('title'));
        $why = trim((string) $request->get('why'));
        $kind = (string) ($request->get('kind') ?? 'tarea');
        if ($title === '' || mb_strlen($why) < 20) {
            return Response::error('Hace falta un título y un porqué de al menos 20 caracteres: qué problema resuelve y de dónde sale la idea.');
        }
        if (! in_array($kind, ['tarea', 'historia'], true)) {
            return Response::error('kind es "tarea" o "historia".');
        }
        $project = Project::query()->where('workspace_id', $workspace->id)->where('slug', (string) $request->get('project_slug'))->first();
        if ($project === null) {
            return Response::error('No encuentro ese proyecto. Usa el slug de projects-list.');
        }
        [$team, $error] = Ideas::teamFor($workspace, $project, $request->get('team_key'));
        if ($team === null) {
            return Response::error((string) $error);
        }
        if (($refusal = Ideas::refusal($workspace, $project, $title)) !== null) {
            return Response::error($refusal);
        }

        $issue = Ideas::propose($workspace, $project, $team, auth()->user(), mb_substr($title, 0, 240), mb_substr($why, 0, 5000), $kind);

        return Response::json([
            'identifier' => $issue->identifier(),
            'url' => '/issues/'.$issue->identifier(),
            'summary' => "Idea {$issue->identifier()} propuesta. Queda en Para decidir; no trabajes en ella hasta que la acepten.",
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_slug' => $schema->string()->description('Project slug from projects-list.')->required(),
            'title' => $schema->string()->description('Short title, as the task would be called.')->required(),
            'why' => $schema->string()->description('What problem it solves and where the idea comes from (code, tasks, client). Markdown.')->required(),
            'kind' => $schema->string()->enum(['tarea', 'historia'])->description('How you see it: "tarea" (concrete work) or "historia" (user story to refine). The person decides.'),
            'team_key' => $schema->string()->description('Only when the project has several teams.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
