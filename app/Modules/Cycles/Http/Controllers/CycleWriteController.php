<?php

declare(strict_types=1);

namespace App\Modules\Cycles\Http\Controllers;

use App\Modules\Cycles\Models\Cycle;
use App\Modules\Cycles\Support\SprintPlanner;
use App\Modules\Teams\Models\Team;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Mutations on cycles from the repo-style UI: create + partial update.
 *
 * Workspace membership is enforced upstream by ResolveWorkspace + auth.
 * Both endpoints resolve the team via the `?team=KEY` query string because
 * cycle numbers are not globally unique — they are scoped per team.
 */
final class CycleWriteController
{
    public function store(Request $request): RedirectResponse
    {
        $workspace = $this->workspace();
        $team = $this->teamFromRequest($request, $workspace);

        $data = $request->validate([
            'name' => 'nullable|string|max:255',
            'number' => 'nullable|integer|min:1',
            // Without dates, the team's sprint cadence decides them.
            'starts_at' => 'nullable|required_with:ends_at|date',
            'ends_at' => 'nullable|required_with:starts_at|date|after_or_equal:starts_at',
            'description' => 'nullable|string',
        ]);

        if (empty($data['starts_at']) && empty($data['number']) && empty($data['name'])) {
            $cycle = app(SprintPlanner::class)->createNext($team);

            return redirect()->route('cycles.show', ['number' => $cycle->number, 'team' => $team->key]);
        }
        if (empty($data['starts_at'])) {
            $dates = app(SprintPlanner::class)->nextDates($team);
            $data['starts_at'] = $dates['starts_at'];
            $data['ends_at'] = $dates['ends_at'];
        }

        $cycle = DB::transaction(function () use ($team, $data): Cycle {
            $number = $data['number'] ?? null;
            if ($number === null || $number === 0) {
                $max = (int) Cycle::query()
                    ->where('team_id', $team->id)
                    ->max('number');
                $number = $max + 1;
            }

            $name = $data['name'] ?? null;
            if ($name === null || $name === '') {
                $name = 'Sprint '.$number;
            }

            return Cycle::create([
                'team_id' => $team->id,
                'name' => $name,
                'number' => $number,
                'description' => $data['description'] ?? null,
                'starts_at' => $data['starts_at'],
                'ends_at' => $data['ends_at'],
            ]);
        });

        return redirect()->route('cycles.show', [
            'number' => $cycle->number,
            'team' => $team->key,
        ]);
    }

    public function update(Request $request, int $number): RedirectResponse
    {
        $workspace = $this->workspace();
        $team = $this->teamFromRequest($request, $workspace);

        $cycle = Cycle::query()
            ->where('team_id', $team->id)
            ->where('number', $number)
            ->first();
        if ($cycle === null) {
            throw new NotFoundHttpException('Cycle not found.');
        }

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'sometimes|nullable|string',
            'starts_at' => 'sometimes|required|date',
            'ends_at' => 'sometimes|required|date',
            'completed_at' => 'sometimes|nullable|date',
        ]);

        $cycle->fill($data)->save();

        return back();
    }

    public function close(Request $request, int $number): RedirectResponse
    {
        $workspace = $this->workspace();
        $team = $this->teamFromRequest($request, $workspace);
        $data = $request->validate(['carry_to' => 'required|in:next,backlog'], [], ['carry_to' => 'destino']);

        $cycle = Cycle::query()->where('team_id', $team->id)->where('number', $number)->firstOrFail();
        abort_if($cycle->completed_at !== null, 409, 'Este sprint ya está cerrado.');

        $result = app(SprintPlanner::class)->close($cycle, $data['carry_to']);

        $msg = "{$cycle->name} cerrado.";
        $m = $result['moved'];
        $b = $result['to_backlog'];
        if ($m > 0) {
            $msg .= ' '.($m === 1 ? '1 tarea pasa' : "{$m} tareas pasan")." a {$result['next']?->name}.";
        }
        if ($b > 0) {
            $msg .= ' '.($b === 1 ? '1 tarea vuelve' : "{$b} tareas vuelven").' al backlog.';
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $msg]);

        return back();
    }

    private function workspace(): Workspace
    {
        if (! app()->bound('current.workspace')) {
            abort(404, 'No hay un espacio de trabajo activo.');
        }
        $w = app('current.workspace');
        if (! $w instanceof Workspace) {
            abort(404, 'No hay un espacio de trabajo activo.');
        }

        return $w;
    }

    private function teamFromRequest(Request $request, Workspace $workspace): Team
    {
        $teamKey = $request->query('team');
        if (! is_string($teamKey) || $teamKey === '') {
            throw new NotFoundHttpException('Team is required.');
        }

        $team = Team::query()
            ->where('workspace_id', $workspace->id)
            ->where('key', strtoupper($teamKey))
            ->first();
        if ($team === null) {
            throw new NotFoundHttpException('Team not found.');
        }

        return $team;
    }
}
