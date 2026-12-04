<?php

declare(strict_types=1);

namespace App\Modules\Cycles\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Support\DevelopmentPlan;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Cycles\Support\SprintPlanner;
use App\Modules\Issues\Models\Issue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Close a cycle (a sprint), exactly like the "Cerrar sprint" button. Unfinished issues (not '
    .'completed or canceled) must go somewhere, so `carry_to` is required: "next" moves them to the '
    .'following open sprint (one is created from the team cadence if none exists), "backlog" takes '
    .'them out of any sprint. Issues blocked by an unfinished offer-package dependency always go to '
    .'the backlog. Two steps: a call without `confirm: true` changes NOTHING and returns exactly what '
    .'would happen — read it to the user, then repeat with `confirm: true`. Undo with `cycles-update` '
    .'and `reopen: true` (moved issues stay where they went).'
)]
class CyclesClose extends Tool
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
            'carry_to' => 'required|in:next,backlog',
            'confirm' => 'sometimes|boolean',
        ], [
            'carry_to.required' => 'Falta carry_to: "next" (las tareas sin terminar pasan al siguiente sprint) o "backlog".',
            'carry_to.in' => 'carry_to debe ser "next" o "backlog".',
        ])->validate();

        [$team, $error] = $this->resolveCycleTeam($workspace, $data['team_key'] ?? null);
        if ($team === null) {
            return Response::error((string) $error);
        }
        [$cycle, $error] = $this->resolveCycleRef($team, $data['cycle'] ?? null);
        if ($cycle === null) {
            return Response::error((string) $error);
        }
        if ($cycle->completed_at !== null) {
            return Response::error("{$cycle->name} ({$team->key} sprint {$cycle->number}) ya está cerrado.");
        }

        if (! in_array($data['confirm'] ?? false, [true, 1, '1', 'true'], true)) {
            return Response::error('No se ha cerrado nada. '.$this->preview($cycle, $data['carry_to'])
                ." Confírmalo con el usuario y repite con team_key: \"{$team->key}\", cycle: \"{$cycle->number}\", "
                ."carry_to: \"{$data['carry_to']}\" y confirm: true.");
        }

        $result = app(SprintPlanner::class)->close($cycle, $data['carry_to']);

        $summary = "{$cycle->name} cerrado.";
        if ($result['moved'] > 0) {
            $summary .= " {$result['moved']} tarea(s) pasan a {$result['next']?->name}.";
        }
        if ($result['to_backlog'] > 0) {
            $summary .= " {$result['to_backlog']} tarea(s) vuelven al backlog.";
        }
        $summary .= " Para deshacer el cierre: cycles-update con cycle: \"{$cycle->number}\" y reopen: true.";

        return Response::json([
            'summary' => $summary,
            'cycle' => $this->cyclePayload($team, $cycle->refresh()),
            'moved' => $result['moved'],
            'to_backlog' => $result['to_backlog'],
            'next' => $result['next'] !== null ? $this->cyclePayload($team, $result['next']) : null,
        ]);
    }

    /** What SprintPlanner::close would do, computed without writing anything. */
    private function preview(Cycle $cycle, string $carryTo): string
    {
        $unfinished = Issue::query()
            ->where('cycle_id', $cycle->id)
            ->whereHas('workflowState', fn ($q) => $q->whereNotIn('type', ['completed', 'canceled']))
            ->get();

        $what = "Se cerraría {$cycle->name} ({$cycle->team?->key} sprint {$cycle->number}).";
        if ($unfinished->isEmpty()) {
            return $what.' No tiene tareas sin terminar.';
        }

        $total = $unfinished->count();
        if ($carryTo === 'backlog') {
            return $what." Sus {$total} tarea(s) sin terminar volverían al backlog.";
        }

        $plan = app(DevelopmentPlan::class);
        $blocked = $unfinished->filter(fn (Issue $i): bool => $plan->blockerFor($i) !== null)->count();
        $next = Cycle::query()
            ->where('team_id', $cycle->team_id)
            ->where('starts_at', '>', $cycle->starts_at)
            ->whereNull('completed_at')
            ->orderBy('starts_at')
            ->first();
        $target = $next !== null ? "a {$next->name}" : 'a un sprint nuevo que se crearía con la cadencia del equipo';

        $text = $what.' '.($total - $blocked)." tarea(s) sin terminar pasarían {$target}.";
        if ($blocked > 0) {
            $text .= " {$blocked} bloqueada(s) por una dependencia de la oferta volverían al backlog.";
        }

        return $text;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'team_key' => $schema->string()->description('Team key (e.g. "ENG"). Optional when the workspace has a single team.'),
            'cycle' => $schema->string()->description('Sprint number within the team (e.g. "3") or "current". Defaults to "current".'),
            'carry_to' => $schema->string()->enum(['next', 'backlog'])->required()->description(
                'Where unfinished issues go: "next" = the following open sprint (created if missing), "backlog" = no sprint.'
            ),
            'confirm' => $schema->boolean()->description('true only after the user confirmed the preview returned by a first call without it.'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
