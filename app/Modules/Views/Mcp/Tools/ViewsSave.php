<?php

declare(strict_types=1);

namespace App\Modules\Views\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Teams\Models\Team;
use App\Modules\Views\Models\IssueView;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Create or edit a saved issue view (a named filter of the issue list, shown under "Vistas"). '
    .'Without `view` it CREATES one (needs `name`); with `view` (an existing name or id from '
    .'`views-list`) it EDITS that view — only its author may. `scope`: "personal" (only you, default), '
    .'"team" (needs `team_key`) or "workspace" (everyone). `filters` uses names: '
    .'{team: "ENG", assignee: email | "me" | "unassigned", state: triage|backlog|unstarted|started|completed|canceled, '
    .'priority: 0-4 or none|urgent|high|medium|low, project: name, labels: [names]}. When editing, '
    .'`filters` REPLACES the whole set. `grouping`: status|priority|assignee|project; `sorting`: priority|updated|created.'
)]
class ViewsSave extends Tool
{
    use ResolvesViewRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        $userId = (int) auth()->id();

        $data = Validator::make($request->all(), [
            'view' => 'nullable|string|max:200',
            'name' => 'required_without:view|nullable|string|max:200',
            'description' => 'sometimes|nullable|string',
            'scope' => 'nullable|in:personal,team,workspace',
            'team_key' => 'nullable|string|max:16',
            'filters' => 'sometimes|nullable|array',
            'grouping' => 'nullable|in:status,priority,assignee,project',
            'sorting' => 'nullable|in:priority,updated,created',
        ], [
            'name.required_without' => 'Falta name para crear la vista (o pasa view para editar una existente).',
            'grouping.in' => 'grouping debe ser status, priority, assignee o project.',
            'sorting.in' => 'sorting debe ser priority, updated o created.',
        ])->validate();

        $view = null;
        if (trim((string) ($data['view'] ?? '')) !== '') {
            [$view, $error] = $this->resolveOwnView($workspace, $userId, (string) $data['view']);
            if ($view === null) {
                return Response::error((string) $error);
            }
        }

        $scope = $data['scope'] ?? $view?->scope?->value ?? 'personal';
        $team = $scope === 'team' ? $view?->team : null;
        if ($scope === 'team' && trim((string) ($data['team_key'] ?? '')) !== '') {
            $team = Team::query()->where('workspace_id', $workspace->id)->where('key', strtoupper(trim($data['team_key'])))->first();
            if ($team === null) {
                return Response::error("No existe el equipo «{$data['team_key']}» en este espacio. No se ha guardado nada.");
            }
        }
        if ($scope === 'team' && $team === null) {
            $keys = Team::query()->where('workspace_id', $workspace->id)->orderBy('key')->pluck('key')->implode(', ');

            return Response::error("Una vista de equipo necesita team_key ({$keys}). No se ha guardado nada.");
        }

        $attributes = ['scope' => $scope, 'team_id' => $team?->id];
        if (array_key_exists('filters', $data) || $view === null) {
            [$filters, $error] = $this->encodeFilters($workspace, $team, (array) ($data['filters'] ?? []));
            if ($filters === null) {
                return Response::error($error.' No se ha guardado nada.');
            }
            $attributes['filters'] = $filters;
        }
        foreach (['name', 'description', 'grouping', 'sorting'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $attributes[$field] = $field === 'name' ? trim($data[$field]) : $data[$field];
            }
        }

        $newName = $attributes['name'] ?? $view?->name;
        $clash = IssueView::query()
            ->where('workspace_id', $workspace->id)
            ->where('owner_user_id', $userId)
            ->when($view !== null, fn ($q) => $q->where('id', '!=', $view->id))
            ->get(['id', 'name'])
            ->first(fn (IssueView $v): bool => mb_strtolower($v->name) === mb_strtolower((string) $newName));
        if ($clash !== null) {
            return Response::error("Ya tienes una vista «{$clash->name}» (id {$clash->id}). Para cambiarla pasa view: \"{$clash->id}\". No se ha guardado nada.");
        }

        $created = $view === null;
        $view = DB::transaction(function () use ($view, $attributes, $workspace, $userId): IssueView {
            if ($view === null) {
                return IssueView::create($attributes + [
                    'workspace_id' => $workspace->id,
                    'owner_user_id' => $userId,
                    'grouping' => 'status',
                    'sorting' => 'priority',
                    'is_favorite' => false,
                ]);
            }
            $view->fill($attributes)->save();

            return $view;
        });
        $view->refresh()->load('team:id,key');

        return Response::json([
            'summary' => ($created ? 'Vista creada' : 'Vista actualizada').": «{$view->name}» ({$view->scope?->value}"
                .($view->team ? " {$view->team->key}" : '').').',
            'view' => $this->presentView($view),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'view' => $schema->string()->description('Existing view to edit: its name or id. Omit to create a new view.'),
            'name' => $schema->string()->description('View name. Required to create; on edit, renames it.'),
            'description' => $schema->string()->description('Optional description.'),
            'scope' => $schema->string()->enum(['personal', 'team', 'workspace'])->description('Who sees it. Defaults to "personal" on create.'),
            'team_key' => $schema->string()->description('Team key, required when scope is "team".'),
            'filters' => $schema->object([
                'team' => $schema->string()->description('Team key (for personal/workspace views; team views use team_key).'),
                'assignee' => $schema->string()->description('Email, "me" (whoever opens the view) or "unassigned".'),
                'state' => $schema->string()->enum(self::STATE_TYPES)->description('Workflow state type.'),
                'priority' => $schema->string()->description('0-4 or none, urgent, high, medium, low.'),
                'project' => $schema->string()->description('Project name or slug.'),
                'labels' => $schema->array()->items($schema->string())->description('Label names; issues must carry all of them.'),
            ])->description('Filters by name. On edit, replaces all filters; pass {} to clear them.'),
            'grouping' => $schema->string()->enum(['status', 'priority', 'assignee', 'project'])->description('Defaults to "status".'),
            'sorting' => $schema->string()->enum(['priority', 'updated', 'created'])->description('Defaults to "priority".'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
