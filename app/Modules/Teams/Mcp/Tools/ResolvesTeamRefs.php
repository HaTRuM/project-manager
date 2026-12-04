<?php

declare(strict_types=1);

namespace App\Modules\Teams\Mcp\Tools;

use App\Modules\Teams\Models\Label;
use App\Modules\Teams\Models\Team;
use App\Modules\Workspaces\Models\Workspace;

/**
 * Human references for the team write tools: a team by key (or exact
 * name, case ignored) and a label by name inside the bound workspace.
 * Never guesses: unknown or ambiguous → an error listing the candidates.
 */
trait ResolvesTeamRefs
{
    /** @return array{0: ?Team, 1: ?string} */
    private function resolveTeamRef(Workspace $workspace, ?string $ref): array
    {
        $teams = Team::query()->where('workspace_id', $workspace->id)->orderBy('key')->get();
        $ref = trim((string) $ref);

        if ($ref === '') {
            return $teams->count() === 1
                ? [$teams->first(), null]
                : [null, 'Indica team_key: este espacio tiene varios equipos ('.$teams->pluck('key')->implode(', ').').'];
        }

        $team = $teams->first(fn (Team $t): bool => strtoupper($t->key) === strtoupper($ref))
            ?? $teams->first(fn (Team $t): bool => mb_strtolower($t->name) === mb_strtolower($ref));

        return $team !== null
            ? [$team, null]
            : [null, "No existe el equipo «{$ref}» en este espacio. Equipos: "
                .($teams->map(fn (Team $t): string => "{$t->key} ({$t->name})")->implode(', ') ?: '(ninguno)').'.'];
    }

    /**
     * A label by name (case ignored) or id. With a team, only that team's
     * labels; without one, any team of the workspace — the same name on
     * several teams is ambiguous.
     *
     * @return array{0: ?Label, 1: ?string}
     */
    private function resolveLabelRef(Workspace $workspace, ?Team $team, string $ref): array
    {
        $ref = trim($ref);
        $labels = Label::query()
            ->whereHas('team', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->when($team !== null, fn ($q) => $q->where('team_id', $team->id))
            ->with('team:id,key')
            ->orderBy('name')
            ->get();

        $matches = $labels->filter(fn (Label $l): bool => mb_strtolower($l->name) === mb_strtolower($ref)
            || (ctype_digit($ref) && (int) $ref === $l->id));

        if ($matches->count() === 1) {
            return [$matches->first(), null];
        }

        $describe = fn (Label $l): string => "{$l->name} ({$l->team?->key}, id {$l->id})";
        if ($matches->count() > 1) {
            return [null, "Varias etiquetas se llaman «{$ref}»: ".$matches->map($describe)->implode(', ')
                .'. Repite con team_key o con el id. No se ha cambiado nada.'];
        }

        $where = $team !== null ? "en {$team->key}" : 'en este espacio';

        return [null, "No existe la etiqueta «{$ref}» {$where}. Etiquetas: "
            .($labels->map($describe)->implode(', ') ?: '(ninguna)').'.'];
    }
}
