<?php

declare(strict_types=1);

namespace App\Modules\Initiatives\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Link projects to an initiative (action="add") or unlink them (action="remove"). `initiative` is its '
    .'slug or name; `projects` is a list of project slugs or names. If any reference is unknown or matches '
    .'several, nothing changes and the error lists the candidates. Projects already linked (add) or not '
    .'linked (remove) are reported and left as they are. Returns the initiative with its projects.'
)]
class InitiativesProjects extends Tool
{
    use ResolvesInitiativeRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        [$initiative, $error] = $this->resolveInitiativeRef($workspace, $request->get('initiative'));
        if ($initiative === null) {
            return Response::error((string) $error);
        }

        $action = $request->get('action');
        if (! in_array($action, ['add', 'remove'], true)) {
            return Response::error('`action` debe ser "add" o "remove".');
        }

        $references = $request->get('projects');
        if (is_string($references)) {
            $references = [$references];
        }
        if (! is_array($references) || $references === []) {
            return Response::error('Falta `projects`: una lista de slugs o nombres de proyecto.');
        }

        $projects = collect();
        foreach ($references as $reference) {
            [$project, $error] = $this->resolveProjectRef($workspace, (string) $reference);
            if ($project === null) {
                return Response::error($error.' No se ha cambiado nada.');
            }
            $projects->put($project->id, $project);
        }

        $linkedIds = $initiative->projects()->pluck('projects.id')->map(fn ($id): int => (int) $id)->all();
        $changed = [];
        $skipped = [];

        DB::transaction(function () use ($initiative, $projects, $linkedIds, $action, &$changed, &$skipped): void {
            $maxOrder = (int) DB::table('initiative_projects')->where('initiative_id', $initiative->id)->max('sort_order');
            foreach ($projects as $project) {
                $isLinked = in_array($project->id, $linkedIds, true);
                if ($action === 'add' && ! $isLinked) {
                    $initiative->projects()->attach($project->id, ['sort_order' => ++$maxOrder]);
                    $changed[] = $project->name;
                } elseif ($action === 'remove' && $isLinked) {
                    $initiative->projects()->detach($project->id);
                    $changed[] = $project->name;
                } else {
                    $skipped[] = $project->name;
                }
            }
        });

        $verb = $action === 'add' ? 'vinculados a' : 'desvinculados de';
        $summary = $changed === []
            ? 'No cambia nada.'
            : 'Proyectos '.$verb." «{$initiative->name}»: ".implode(', ', $changed).'.';
        if ($skipped !== []) {
            $summary .= ($action === 'add' ? ' Ya estaban vinculados: ' : ' No estaban vinculados: ').implode(', ', $skipped).'.';
        }

        return Response::json([
            'summary' => $summary,
            'initiative' => $this->presentInitiative($initiative->fresh()),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'initiative' => $schema->string()->description('Initiative slug or name.')->required(),
            'action' => $schema->string()->enum(['add', 'remove'])->required(),
            'projects' => $schema->array()->items($schema->string())->description('Project slugs or names.')->required(),
            'workspace_slug' => $schema->string(),
        ];
    }
}
