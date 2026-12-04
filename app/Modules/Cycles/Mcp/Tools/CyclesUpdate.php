<?php

declare(strict_types=1);

namespace App\Modules\Cycles\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Edit a cycle (a sprint): rename it, change its goal (`description`) or move its dates. '
    .'Address it with `team_key` (optional when the workspace has one team) and `cycle` — the '
    .'sprint number or "current". Pass only the fields to change. `reopen: true` reopens a sprint '
    .'closed by mistake with `cycles-close` (issues moved at close stay where they went). '
    .'To close a sprint use `cycles-close`; to move issues in or out use `issues-update` with `cycle_number`.'
)]
class CyclesUpdate extends Tool
{
    use ResolvesCycleRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $data = Validator::make($request->all(), [
            'team_key' => 'nullable|string|max:16',
            'cycle' => 'nullable',
            'name' => 'sometimes|required|string|max:255',
            'description' => 'sometimes|nullable|string',
            'starts_at' => 'sometimes|required|date',
            'ends_at' => 'sometimes|required|date',
            'reopen' => 'sometimes|boolean',
        ])->validate();

        [$team, $error] = $this->resolveCycleTeam($workspace, $data['team_key'] ?? null);
        if ($team === null) {
            return Response::error((string) $error);
        }
        [$cycle, $error] = $this->resolveCycleRef($team, $data['cycle'] ?? null);
        if ($cycle === null) {
            return Response::error((string) $error);
        }

        $changes = array_intersect_key($data, array_flip(['name', 'description', 'starts_at', 'ends_at']));
        if (array_key_exists('description', $changes) && trim((string) $changes['description']) === '') {
            $changes['description'] = null;
        }
        $reopen = in_array($data['reopen'] ?? false, [true, 1, '1', 'true'], true);
        if ($reopen) {
            if ($cycle->completed_at === null) {
                return Response::error("{$cycle->name} no está cerrado; no hay nada que reabrir. No se ha cambiado nada.");
            }
            $changes['completed_at'] = null;
        }
        if ($changes === []) {
            return Response::error('No hay nada que cambiar: pasa name, description, starts_at, ends_at o reopen.');
        }

        $starts = CarbonImmutable::parse($changes['starts_at'] ?? $cycle->starts_at);
        $ends = CarbonImmutable::parse($changes['ends_at'] ?? $cycle->ends_at);
        if ($ends->lt($starts)) {
            return Response::error("La fecha de fin ({$ends->toDateString()}) es anterior a la de inicio ({$starts->toDateString()}). No se ha cambiado nada.");
        }

        DB::transaction(fn () => $cycle->fill($changes)->save());
        $cycle->refresh();

        $fields = array_keys($changes);
        $label = [
            'name' => 'nombre', 'description' => 'objetivo', 'starts_at' => 'inicio', 'ends_at' => 'fin', 'completed_at' => 'reabierto',
        ];

        return Response::json([
            'summary' => "{$team->key} sprint {$cycle->number} «{$cycle->name}» actualizado: "
                .implode(', ', array_map(fn (string $f): string => $label[$f], $fields)).'.',
            'cycle' => $this->cyclePayload($team, $cycle),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'team_key' => $schema->string()->description('Team key (e.g. "ENG"). Optional when the workspace has a single team.'),
            'cycle' => $schema->string()->description('Sprint number within the team (e.g. "3") or "current" for the sprint running today. Defaults to "current".'),
            'name' => $schema->string()->description('New sprint name.'),
            'description' => $schema->string()->description('Sprint goal / commitment. Pass an empty string to clear it.'),
            'starts_at' => $schema->string()->description('YYYY-MM-DD. New first day.'),
            'ends_at' => $schema->string()->description('YYYY-MM-DD. New last day (not before starts_at).'),
            'reopen' => $schema->boolean()->description('true to reopen a sprint that was closed with cycles-close.'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
