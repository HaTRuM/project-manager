<?php

declare(strict_types=1);

namespace App\Modules\Cycles\Mcp\Tools;

use App\Modules\Cycles\Models\Cycle;
use App\Modules\Teams\Models\Team;
use App\Modules\Workspaces\Models\Workspace;

/**
 * Human references to a cycle for the write tools: a team key (optional
 * when the workspace has one team) plus a sprint number or "current".
 * Never guesses: an unknown or missing reference is an error that lists
 * what the caller may pass instead.
 */
trait ResolvesCycleRefs
{
    /** @return array{0: ?Team, 1: ?string} */
    private function resolveCycleTeam(Workspace $workspace, ?string $teamKey): array
    {
        $teams = Team::query()->where('workspace_id', $workspace->id)->orderBy('key')->get(['id', 'key', 'name']);
        $teamKey = trim((string) $teamKey);

        if ($teamKey === '') {
            if ($teams->count() === 1) {
                return [$teams->first(), null];
            }

            return [null, 'Indica team_key: este espacio tiene varios equipos ('.$teams->pluck('key')->implode(', ').').'];
        }

        $team = $teams->first(fn (Team $t): bool => strtoupper($t->key) === strtoupper($teamKey));
        if ($team === null) {
            return [null, "No existe el equipo «{$teamKey}» en este espacio. Equipos: ".($teams->pluck('key')->implode(', ') ?: '(ninguno)').'.'];
        }

        return [$team, null];
    }

    /**
     * `$ref` is a sprint number, "current", or null (= current).
     *
     * @return array{0: ?Cycle, 1: ?string}
     */
    private function resolveCycleRef(Team $team, mixed $ref): array
    {
        $ref = is_string($ref) ? trim($ref) : $ref;

        if ($ref === null || $ref === '' || (is_string($ref) && in_array(mb_strtolower($ref), ['current', 'actual'], true))) {
            $cycle = Cycle::query()
                ->where('team_id', $team->id)
                ->whereNull('completed_at')
                ->where('starts_at', '<=', now())
                ->where('ends_at', '>=', now())
                ->orderByDesc('starts_at')
                ->first();

            return $cycle !== null
                ? [$cycle, null]
                : [null, "{$team->key} no tiene ningún sprint en curso. ".$this->cycleCandidates($team)];
        }

        if (! is_numeric($ref) || (int) $ref < 1) {
            return [null, "«{$ref}» no es un número de sprint. Pasa el número (p. ej. 3) o \"current\"."];
        }

        $cycle = Cycle::query()->where('team_id', $team->id)->where('number', (int) $ref)->first();

        return $cycle !== null
            ? [$cycle, null]
            : [null, "No existe el sprint {$ref} en {$team->key}. ".$this->cycleCandidates($team)];
    }

    private function cycleCandidates(Team $team): string
    {
        $list = Cycle::query()
            ->where('team_id', $team->id)
            ->orderByDesc('number')
            ->limit(10)
            ->get(['number', 'name', 'completed_at'])
            ->map(fn (Cycle $c): string => "{$c->number} ({$c->name}".($c->completed_at !== null ? ', cerrado' : '').')')
            ->implode(', ');

        return $list === '' ? 'El equipo no tiene sprints.' : "Sprints: {$list}.";
    }

    /** @return array<string, mixed> */
    private function cyclePayload(Team $team, Cycle $cycle): array
    {
        return [
            'team_key' => $team->key,
            'number' => $cycle->number,
            'name' => $cycle->name,
            'description' => $cycle->description,
            'starts_at' => $cycle->starts_at?->toDateString(),
            'ends_at' => $cycle->ends_at?->toDateString(),
            'completed_at' => $cycle->completed_at?->toIso8601String(),
            'url' => "/cycles/{$cycle->number}?team={$team->key}",
        ];
    }
}
