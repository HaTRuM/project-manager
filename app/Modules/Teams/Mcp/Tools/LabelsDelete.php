<?php

declare(strict_types=1);

namespace App\Modules\Teams\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Delete a label for good (workspace owners/admins only, like the web): it disappears from every '
    .'issue that carries it, and that cannot be undone. Two steps: a call without `confirm: true` '
    .'deletes NOTHING and says which label would go and how many issues carry it — read it to the '
    .'user, then repeat with `confirm: true`. Pick the label by name (case ignored) or id; pass '
    .'`team_key` when several teams share the name.'
)]
class LabelsDelete extends Tool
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
            'confirm' => 'sometimes|boolean',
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

        $teamKey = (string) $label->team?->key;
        $issues = $label->issues()->count();
        $what = "la etiqueta «{$label->name}» de {$teamKey}";

        if (! in_array($data['confirm'] ?? false, [true, 1, '1', 'true'], true)) {
            return Response::error("No se ha borrado nada. Se borraría {$what}, que llevan {$issues} tarea(s); "
                ."la perderían y no se puede deshacer. Confírmalo con el usuario y repite con label: \"{$label->name}\", "
                ."team_key: \"{$teamKey}\" y confirm: true.");
        }

        DB::transaction(fn () => $label->delete());

        return Response::json([
            'summary' => ucfirst($what)." borrada; {$issues} tarea(s) la han perdido.",
            'deleted' => ['team_key' => $teamKey, 'name' => $label->name],
            'issues_affected' => $issues,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'label' => $schema->string()->required()->description('Label name (case ignored) or id.'),
            'team_key' => $schema->string()->description('Team key, needed only when several teams have a label with that name.'),
            'confirm' => $schema->boolean()->description('true only after the user confirmed the preview returned by a first call without it.'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
