<?php

declare(strict_types=1);

namespace App\Modules\Teams\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Teams\Models\Team;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Change a team\'s settings, like its settings page (workspace owners/admins only): name, '
    .'description, color, icon, linked GitHub repository and sprint cadence (length in weeks and '
    .'start weekday, used when a sprint is created or closed without dates). Pass only the fields '
    .'to change. The team key (ENG in ENG-123) never changes.'
)]
class TeamsUpdate extends Tool
{
    use ResolvesTeamRefs;
    use ResolvesWorkspace;

    private const FIELDS = [
        'name' => 'nombre', 'description' => 'descripción', 'color' => 'color', 'icon' => 'icono',
        'github_repo_full_name' => 'repositorio', 'sprint_length_weeks' => 'duración del sprint',
        'sprint_start_weekday' => 'día de inicio del sprint',
    ];

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($r = $this->roleRefusal($workspace, 'admin')) !== null) {
            return Response::error($r);
        }

        // Same rules as TeamWriteController::update.
        $data = Validator::make($request->all(), [
            'team_key' => 'required|string|max:80',
            'name' => 'sometimes|required|string|max:80',
            'color' => 'sometimes|nullable|string|max:9|regex:/^#?[0-9A-Fa-f]{3,8}$/',
            'icon' => 'sometimes|nullable|string|max:32',
            'description' => 'sometimes|nullable|string|max:500',
            'github_repo_full_name' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._-]+\/[A-Za-z0-9._-]+$/'],
            'sprint_length_weeks' => 'sometimes|integer|min:1|max:8',
            'sprint_start_weekday' => 'sometimes|integer|min:1|max:7',
        ], [
            'github_repo_full_name.regex' => 'El repositorio debe tener la forma propietario/repo.',
        ])->validate();

        [$team, $error] = $this->resolveTeamRef($workspace, $data['team_key']);
        if ($team === null) {
            return Response::error((string) $error);
        }

        $changes = array_intersect_key($data, self::FIELDS);
        if ($changes === []) {
            return Response::error('No hay nada que cambiar: pasa alguno de '.implode(', ', array_keys(self::FIELDS)).'.');
        }
        foreach (['github_repo_full_name', 'description', 'icon', 'color'] as $nullable) {
            if (array_key_exists($nullable, $changes) && trim((string) $changes[$nullable]) === '') {
                $changes[$nullable] = null;
            }
        }
        if (is_string($changes['color'] ?? null) && ! str_starts_with($changes['color'], '#')) {
            $changes['color'] = '#'.$changes['color'];
        }

        DB::transaction(fn () => $team->fill($changes)->save());

        return Response::json([
            'summary' => "Equipo {$team->key} actualizado: "
                .implode(', ', array_map(fn (string $f): string => self::FIELDS[$f], array_keys($changes))).'.',
            'team' => $this->teamPayload($team->refresh()),
        ]);
    }

    /** @return array<string, mixed> */
    private function teamPayload(Team $team): array
    {
        return $team->only([
            'key', 'name', 'description', 'color', 'icon', 'github_repo_full_name', 'sprint_length_weeks', 'sprint_start_weekday',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'team_key' => $schema->string()->required()->description('Team key (e.g. "ENG") or exact team name.'),
            'name' => $schema->string()->description('New team name.'),
            'description' => $schema->string()->description('Up to 500 characters. Empty string clears it.'),
            'color' => $schema->string()->description('Hex color, e.g. "#22c55e".'),
            'icon' => $schema->string()->description('Icon name (max 32 chars).'),
            'github_repo_full_name' => $schema->string()->description('GitHub repository as "owner/repo". Empty string unlinks it.'),
            'sprint_length_weeks' => $schema->integer()->description('Sprint length in weeks, 1–8.'),
            'sprint_start_weekday' => $schema->integer()->description('ISO weekday sprints start on: 1 = Monday … 7 = Sunday.'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
