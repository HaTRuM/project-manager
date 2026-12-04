<?php

declare(strict_types=1);

namespace App\Modules\Teams\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Teams\Models\Label;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Rename a label or change its color or description (workspace owners/admins only, like the '
    .'web). Pick the label by `label` = its current name (case ignored) or id from `labels-list`; '
    .'pass `team_key` when several teams have a label with that name. Issues keep the label. '
    .'To create labels use `labels-ensure`; to delete one, `labels-delete`.'
)]
class LabelsUpdate extends Tool
{
    use ResolvesTeamRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($r = $this->roleRefusal($workspace, 'admin')) !== null) {
            return Response::error($r);
        }

        $data = Validator::make($request->all(), [
            'label' => 'required|string|max:80',
            'team_key' => 'nullable|string|max:80',
            'name' => 'sometimes|required|string|max:80',
            'color' => 'sometimes|string|max:9|regex:/^#?[0-9A-Fa-f]{3,8}$/',
            'description' => 'sometimes|nullable|string|max:255',
        ])->validate();

        $team = null;
        if (trim((string) ($data['team_key'] ?? '')) !== '') {
            [$team, $error] = $this->resolveTeamRef($workspace, $data['team_key']);
            if ($team === null) {
                return Response::error((string) $error);
            }
        }
        [$label, $error] = $this->resolveLabelRef($workspace, $team, $data['label']);
        if ($label === null) {
            return Response::error((string) $error);
        }

        $changes = array_intersect_key($data, array_flip(['name', 'color', 'description']));
        if ($changes === []) {
            return Response::error('No hay nada que cambiar: pasa name, color o description.');
        }
        if (isset($changes['name'])) {
            $changes['name'] = trim($changes['name']);
            $clash = Label::query()
                ->where('team_id', $label->team_id)
                ->where('id', '!=', $label->id)
                ->get(['name'])
                ->first(fn (Label $l): bool => mb_strtolower($l->name) === mb_strtolower($changes['name']));
            if ($clash !== null) {
                return Response::error("{$label->team?->key} ya tiene una etiqueta «{$clash->name}». No se ha cambiado nada.");
            }
        }
        if (isset($changes['color']) && ! str_starts_with($changes['color'], '#')) {
            $changes['color'] = '#'.$changes['color'];
        }
        if (array_key_exists('description', $changes) && trim((string) $changes['description']) === '') {
            $changes['description'] = null;
        }

        $before = $label->name;
        DB::transaction(fn () => $label->fill($changes)->save());

        return Response::json([
            'summary' => "Etiqueta «{$before}» de {$label->team?->key} actualizada"
                .($label->name !== $before ? " (ahora «{$label->name}»)" : '').'.',
            'label' => [
                'id' => $label->id,
                'team_key' => $label->team?->key,
                'name' => $label->name,
                'color' => $label->color,
                'description' => $label->description,
            ],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'label' => $schema->string()->required()->description('Current label name (case ignored) or its id.'),
            'team_key' => $schema->string()->description('Team key, needed only when several teams have a label with that name.'),
            'name' => $schema->string()->description('New name.'),
            'color' => $schema->string()->description('Hex color, e.g. "#22c55e".'),
            'description' => $schema->string()->description('New description. Empty string clears it.'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
