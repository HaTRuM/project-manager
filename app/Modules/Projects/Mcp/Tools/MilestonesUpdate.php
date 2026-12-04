<?php

declare(strict_types=1);

namespace App\Modules\Projects\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Projects\Models\ProjectMilestone;
use App\Modules\Projects\Support\ProjectActivityRecorder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Change a milestone of a project: rename it, edit its description, move or clear its target date, or '
    .'mark it completed / reopen it. `project` is the project slug or name; `milestone` is the milestone '
    .'name (or id) inside that project — several matches are an error that lists them, nothing is guessed. '
    .'Only the fields you pass change; pass target_date "" to clear it. `completed: true` stamps today '
    .'(an already completed milestone keeps its date); `completed: false` reopens it. Milestones cannot be '
    .'deleted (the web does not allow it either).'
)]
class MilestonesUpdate extends Tool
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

        $input = $request->all();
        foreach (['description', 'target_date'] as $field) {
            if (array_key_exists($field, $input)) {
                $input[$field] = $this->blankToNull($input[$field]);
            }
        }

        $validator = Validator::make($input, [
            'milestone' => 'required',
            'name' => 'sometimes|required|string|max:200',
            'description' => 'sometimes|nullable|string',
            'target_date' => 'sometimes|nullable|date',
            'completed' => 'sometimes|boolean',
        ], [
            'milestone.required' => 'Falta `milestone`: su nombre o id.',
            'name.required' => 'El nombre no puede quedar vacío.',
            'target_date.date' => 'target_date debe ser una fecha (AAAA-MM-DD).',
            'completed.boolean' => 'completed debe ser true o false.',
        ]);
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }
        $data = $validator->validated();

        [$milestone, $error] = $this->resolveMilestone($project->id, (string) $data['milestone'], $project->name);
        if ($milestone === null) {
            return Response::error($error);
        }

        $changes = array_intersect_key($data, array_flip(['name', 'description', 'target_date']));
        if (array_key_exists('completed', $data)) {
            $changes['completed_at'] = $this->confirmed($data['completed']) ? ($milestone->completed_at ?? now()) : null;
        }
        if ($changes === []) {
            return Response::error('No has pasado ningún cambio: name, description, target_date o completed.');
        }

        $wasCompleted = $milestone->completed_at !== null;

        DB::transaction(function () use ($project, $milestone, $changes, $wasCompleted): void {
            $milestone->fill($changes);
            $changedFields = array_values(array_diff(array_keys($milestone->getDirty()), ['completed_at']));
            $milestone->save();

            app(ProjectActivityRecorder::class)->milestoneUpdated($project, $milestone, $changedFields, $wasCompleted, auth()->id());
        });

        $milestone->refresh();
        $state = $milestone->completed_at !== null ? 'completado' : 'abierto';

        return Response::json([
            'summary' => "Hito «{$milestone->name}» de «{$project->name}» actualizado ({$state}).",
            'milestone' => [
                'id' => $milestone->id,
                'name' => $milestone->name,
                'description' => $milestone->description,
                'target_date' => $milestone->target_date?->toDateString(),
                'completed_at' => $milestone->completed_at?->toIso8601String(),
            ],
            'project_slug' => $project->slug,
        ]);
    }

    /**
     * @return array{0: ?ProjectMilestone, 1: string}
     */
    private function resolveMilestone(int $projectId, string $reference, string $projectName): array
    {
        $reference = trim($reference);
        $milestones = ProjectMilestone::query()->where('project_id', $projectId)->orderBy('sort_order')->get();

        if (ctype_digit($reference) && ($byId = $milestones->firstWhere('id', (int) $reference)) !== null) {
            return [$byId, ''];
        }

        $matches = $milestones->filter(fn (ProjectMilestone $m): bool => $this->normalizeRef($m->name) === $this->normalizeRef($reference));
        if ($matches->isEmpty()) {
            $matches = $milestones->filter(fn (ProjectMilestone $m): bool => $this->matchesAllWords($m->name, $reference));
        }

        if ($matches->count() === 1) {
            return [$matches->first(), ''];
        }

        $names = $milestones->map(fn (ProjectMilestone $m): string => "{$m->name} (id {$m->id})")->implode(', ');
        if ($matches->count() > 1) {
            $listed = $matches->map(fn (ProjectMilestone $m): string => "{$m->name} (id {$m->id})")->implode(', ');

            return [null, "Varios hitos de «{$projectName}» coinciden con «{$reference}»: {$listed}. ¿Cuál? Usa el id."];
        }

        return [null, "Ningún hito de «{$projectName}» coincide con «{$reference}». Hitos: ".($names !== '' ? $names : 'ninguno').'.'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project slug or name.')->required(),
            'milestone' => $schema->string()->description('Milestone name (or numeric id) inside that project.')->required(),
            'name' => $schema->string()->description('New name.'),
            'description' => $schema->string()->description('New description; "" clears it.'),
            'target_date' => $schema->string()->description('YYYY-MM-DD; "" clears it.'),
            'completed' => $schema->boolean()->description('true marks it completed, false reopens it.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
