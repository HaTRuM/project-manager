<?php

declare(strict_types=1);

namespace App\Modules\Projects\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\ProjectActivity;
use App\Modules\Teams\Models\Label;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Put a label on a project or take it off. action="add": the label must already exist in one of the '
    .'teams the project belongs to (see `labels-list`; create it with `labels-ensure`). action="remove": '
    .'one of the labels the project has. `label` is the label name; if two of the project teams have a '
    .'label with that name, pass `team_key` too (the error lists them). Returns the project labels after '
    .'the change.'
)]
class ProjectsLabels extends Tool
{
    use ResolvesProjectRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        [$project, $error] = $this->resolveProjectRef($workspace, $request->get('project'));
        if ($project === null) {
            return Response::error((string) $error);
        }

        $action = $request->get('action');
        if (! in_array($action, ['add', 'remove'], true)) {
            return Response::error('`action` debe ser "add" o "remove".');
        }
        $name = trim((string) $request->get('label', ''));
        if ($name === '') {
            return Response::error('Falta `label`: el nombre de la etiqueta.');
        }
        $teamKey = strtoupper(trim((string) $request->get('team_key', '')));

        // Candidates: labels of the project teams (add) or labels on the project (remove).
        $pool = $action === 'add'
            ? Label::query()->whereIn('team_id', $project->teams()->pluck('teams.id'))->with('team:id,key')->get()
            : $project->labels()->with('team:id,key')->get();

        $matches = $pool->filter(fn (Label $l): bool => $this->normalizeRef($l->name) === $this->normalizeRef($name));
        if ($teamKey !== '') {
            $matches = $matches->filter(fn (Label $l): bool => $l->team?->key === $teamKey);
        }

        if ($matches->count() > 1) {
            return Response::error("Varias etiquetas se llaman «{$name}»: ".$this->listLabels($matches).'. Pasa `team_key`.');
        }
        $label = $matches->first();
        if ($label === null) {
            $where = $action === 'add' ? 'en los equipos del proyecto' : 'en el proyecto';
            $available = $pool->isEmpty() ? 'ninguna' : $this->listLabels($pool);

            return Response::error("No hay ninguna etiqueta «{$name}» {$where} «{$project->name}». Disponibles: {$available}.");
        }

        $changed = DB::transaction(function () use ($project, $label, $action): bool {
            $attached = $project->labels()->where('labels.id', $label->id)->exists();
            if ($action === 'add' && ! $attached) {
                $project->labels()->syncWithoutDetaching([$label->id]);
            } elseif ($action === 'remove' && $attached) {
                $project->labels()->detach($label->id);
            } else {
                return false;
            }

            ProjectActivity::create([
                'project_id' => $project->id,
                'actor_user_id' => auth()->id(),
                'kind' => $action === 'add' ? 'label_added' : 'label_removed',
                'payload' => ['label_id' => $label->id, 'label_name' => $label->name, 'label_color' => $label->color],
                'occurred_at' => now(),
            ]);

            return true;
        });

        $summary = match (true) {
            ! $changed && $action === 'add' => "«{$project->name}» ya tenía la etiqueta «{$label->name}».",
            $action === 'add' => "Etiqueta «{$label->name}» añadida a «{$project->name}».",
            default => "Etiqueta «{$label->name}» quitada de «{$project->name}».",
        };

        return Response::json([
            'summary' => $summary,
            'project_slug' => $project->slug,
            'labels' => $this->present($project),
        ]);
    }

    /** @param Collection<int, Label> $labels */
    private function listLabels(Collection $labels): string
    {
        return $labels->map(fn (Label $l): string => "{$l->name} ({$l->team?->key})")->implode(', ');
    }

    /** @return list<array{name: string, team_key: ?string, color: ?string}> */
    private function present(Project $project): array
    {
        return $project->labels()->with('team:id,key')->orderBy('labels.name')->get()
            ->map(fn (Label $l): array => ['name' => $l->name, 'team_key' => $l->team?->key, 'color' => $l->color])
            ->values()->all();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project slug or name.')->required(),
            'action' => $schema->string()->enum(['add', 'remove'])->required(),
            'label' => $schema->string()->description('Label name.')->required(),
            'team_key' => $schema->string()->description('Team key (e.g. "ENG"), only to tell apart two labels with the same name.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
