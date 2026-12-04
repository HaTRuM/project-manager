<?php

declare(strict_types=1);

namespace App\Modules\Views\Mcp\Tools;

use App\Models\User;
use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Models\Label;
use App\Modules\Teams\Models\Team;
use App\Modules\Views\Models\IssueView;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;

/**
 * Human references for the saved-view write tools: a view by name or id
 * among those the caller can see, and filters given with names (team key,
 * email, project name, label names) turned into the exact stored shape
 * IssueViewShowController::expandFilters reads — anything else would be
 * dropped silently when the view is opened.
 */
trait ResolvesViewRefs
{
    private const STATE_TYPES = ['triage', 'backlog', 'unstarted', 'started', 'completed', 'canceled'];

    private const PRIORITIES = ['none' => 0, 'urgent' => 1, 'high' => 2, 'medium' => 3, 'low' => 4];

    /** Views the user can see: workspace and team views, plus their own personal ones (as views-list). */
    private function visibleViews(Workspace $workspace, int $userId): Builder
    {
        return IssueView::query()
            ->where('workspace_id', $workspace->id)
            ->where(fn ($q) => $q->whereIn('scope', ['workspace', 'team'])
                ->orWhere(fn ($qq) => $qq->where('scope', 'personal')->where('owner_user_id', $userId)));
    }

    /**
     * A view the caller owns, by name (case ignored) or id. Views of others
     * are named in the error, never changed.
     *
     * @return array{0: ?IssueView, 1: ?string}
     */
    private function resolveOwnView(Workspace $workspace, int $userId, string $ref): array
    {
        $ref = trim($ref);
        $views = $this->visibleViews($workspace, $userId)->with('owner:id,name')->orderBy('name')->get();
        $matches = $views->filter(fn (IssueView $v): bool => mb_strtolower($v->name) === mb_strtolower($ref)
            || (ctype_digit($ref) && (int) $ref === $v->id));
        $mine = $matches->filter(fn (IssueView $v): bool => (int) $v->owner_user_id === $userId);

        if ($mine->count() === 1) {
            return [$mine->first(), null];
        }
        $describe = fn (IssueView $v): string => "«{$v->name}» (id {$v->id}, {$v->scope?->value}, de {$v->owner?->name})";
        if ($mine->count() > 1) {
            return [null, "Tienes varias vistas «{$ref}»: ".$mine->map($describe)->implode(', ').'. Repite con view = el id. No se ha cambiado nada.'];
        }
        if ($matches->isNotEmpty()) {
            return [null, 'Solo su autor puede cambiar o borrar '.$matches->map($describe)->implode(', ').'. No se ha cambiado nada.'];
        }

        $own = $views->filter(fn (IssueView $v): bool => (int) $v->owner_user_id === $userId);

        return [null, "No tienes ninguna vista «{$ref}». Tus vistas: ".($own->map($describe)->implode(', ') ?: '(ninguna)').'.'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: ?array<string, mixed>, 1: ?string}
     */
    private function encodeFilters(Workspace $workspace, ?Team $scopeTeam, array $input): array
    {
        $out = [];
        $team = $scopeTeam;

        if (! empty($input['team']) && $scopeTeam === null) {
            $team = Team::query()->where('workspace_id', $workspace->id)->where('key', strtoupper(trim((string) $input['team'])))->first();
            if ($team === null) {
                return [null, "Filtro team: no existe el equipo «{$input['team']}» en este espacio."];
            }
            $out['team'] = $team->key;
        }

        if (isset($input['assignee']) && trim((string) $input['assignee']) !== '') {
            $who = mb_strtolower(trim((string) $input['assignee']));
            if (in_array($who, ['me', 'unassigned'], true)) {
                $out['assignee'] = $who;
            } else {
                $id = $this->resolveWorkspaceMember($who, $workspace, (int) auth()->id());
                if (! is_int($id)) {
                    return [null, "Filtro assignee: «{$who}» no es miembro de este espacio. Usa un email, \"me\" o \"unassigned\"."];
                }
                $out['assignee'] = (string) $id;
            }
        }

        if (isset($input['state']) && trim((string) $input['state']) !== '') {
            $state = mb_strtolower(trim((string) $input['state']));
            if (! in_array($state, self::STATE_TYPES, true)) {
                return [null, 'Filtro state: debe ser uno de '.implode(', ', self::STATE_TYPES).'.'];
            }
            $out['state'] = $state;
        }

        if (isset($input['priority']) && $input['priority'] !== '') {
            $p = $input['priority'];
            $value = is_numeric($p) ? (int) $p : (self::PRIORITIES[mb_strtolower(trim((string) $p))] ?? null);
            if ($value === null || $value < 0 || $value > 4) {
                return [null, 'Filtro priority: 0-4 o none, urgent, high, medium, low.'];
            }
            $out['priority'] = $value;
        }

        if (isset($input['project']) && trim((string) $input['project']) !== '') {
            $ref = trim((string) $input['project']);
            $projects = Project::query()->where('workspace_id', $workspace->id)->get(['id', 'name', 'slug']);
            $found = $projects->filter(fn (Project $p): bool => mb_strtolower($p->name) === mb_strtolower($ref) || $p->slug === $ref);
            if ($found->count() !== 1) {
                return [null, 'Filtro project: '.($found->isEmpty() ? 'no existe' : 'hay varios')." «{$ref}». Proyectos: "
                    .($projects->pluck('name')->implode(', ') ?: '(ninguno)').'.'];
            }
            $out['project'] = $found->first()->id;
        }

        if (! empty($input['labels'])) {
            $names = is_array($input['labels']) ? $input['labels'] : [$input['labels']];
            $labels = Label::query()
                ->whereHas('team', fn ($q) => $q->where('workspace_id', $workspace->id))
                ->when($team !== null, fn ($q) => $q->where('team_id', $team->id))
                ->with('team:id,key')
                ->get();
            $ids = [];
            foreach ($names as $name) {
                $hits = $labels->filter(fn (Label $l): bool => mb_strtolower($l->name) === mb_strtolower(trim((string) $name)));
                if ($hits->count() !== 1) {
                    return [null, 'Filtro labels: '.($hits->isEmpty() ? 'no existe' : 'varios equipos tienen')." la etiqueta «{$name}»"
                        .($hits->isEmpty() ? '' : ' — indica el equipo con scope team o filters.team').'. Etiquetas: '
                        .($labels->map(fn (Label $l): string => "{$l->name} ({$l->team?->key})")->implode(', ') ?: '(ninguna)').'.'];
                }
                $ids[] = $hits->first()->id;
            }
            $out['labels'] = array_values(array_unique($ids));
        }

        return [$out, null];
    }

    /** @return array<string, mixed> */
    private function presentView(IssueView $view): array
    {
        $filters = is_array($view->filters) ? $view->filters : [];
        if (isset($filters['assignee']) && ctype_digit((string) $filters['assignee'])) {
            $filters['assignee'] = User::query()->whereKey((int) $filters['assignee'])->value('email');
        }
        if (isset($filters['project'])) {
            $filters['project'] = Project::query()->whereKey((int) $filters['project'])->value('name');
        }
        if (! empty($filters['labels'])) {
            $filters['labels'] = Label::query()->whereIn('id', $filters['labels'])->orderBy('name')->pluck('name')->all();
        }

        return [
            'id' => $view->id,
            'name' => $view->name,
            'description' => $view->description,
            'scope' => $view->scope?->value,
            'team_key' => $view->team?->key,
            'filters' => $filters,
            'grouping' => $view->grouping,
            'sorting' => $view->sorting,
            'url' => '/views/'.$view->id,
        ];
    }
}
