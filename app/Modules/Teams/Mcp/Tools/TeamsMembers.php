<?php

declare(strict_types=1);

namespace App\Modules\Teams\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Models\User;
use App\Modules\Teams\Models\Team;
use App\Modules\Teams\Models\TeamMember;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'List, add or remove the members of a team (workspace owners/admins only, like the web). '
    .'`action`: "list", "add" (a workspace member by `user` = email or "me", with `role` "member" '
    .'or "lead") or "remove". Only people already in the workspace can join a team — invite '
    .'newcomers with `workspace-invite` first.'
)]
class TeamsMembers extends Tool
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
            'action' => 'required|in:list,add,remove',
            'team_key' => 'required|string|max:80',
            'user' => 'required_unless:action,list|nullable|string|max:255',
            'role' => 'nullable|in:member,lead',
        ])->validate();

        [$team, $error] = $this->resolveTeamRef($workspace, $data['team_key']);
        if ($team === null) {
            return Response::error((string) $error);
        }

        if ($data['action'] === 'list') {
            return $this->respond($team, null);
        }

        $userRef = trim((string) $data['user']);
        $userId = $this->resolveWorkspaceMember($userRef, $workspace, (int) auth()->id());
        if (! is_int($userId)) {
            return Response::error("«{$userRef}» no es miembro de este espacio. Para traer a alguien nuevo usa workspace-invite. No se ha cambiado nada.");
        }
        $user = User::query()->findOrFail($userId);
        $existing = TeamMember::query()->where('team_id', $team->id)->where('user_id', $userId)->first();

        if ($data['action'] === 'add') {
            if ($existing !== null) {
                return Response::error("{$user->name} ya es miembro de {$team->key} (rol {$existing->role}). No se ha cambiado nada.");
            }
            $role = $data['role'] ?? 'member';
            DB::transaction(fn () => TeamMember::query()->create(['team_id' => $team->id, 'user_id' => $userId, 'role' => $role]));

            return $this->respond($team, "{$user->name} entra en {$team->key} como {$role}.");
        }

        if ($existing === null) {
            return Response::error("{$user->name} no está en {$team->key}. Miembros: ".$this->memberNames($team).'. No se ha cambiado nada.');
        }
        DB::transaction(fn () => $existing->delete());

        return $this->respond($team, "{$user->name} sale de {$team->key}.");
    }

    private function respond(Team $team, ?string $summary): Response
    {
        $members = $this->members($team);

        return Response::json([
            'summary' => $summary ?? "{$team->key} tiene ".count($members).' miembro(s).',
            'team_key' => $team->key,
            'members' => $members,
        ]);
    }

    /** @return list<array{name: string, email: string, role: string}> */
    private function members(Team $team): array
    {
        return TeamMember::query()
            ->where('team_id', $team->id)
            ->join('users', 'users.id', '=', 'team_members.user_id')
            ->orderBy('users.name')
            ->get(['users.name', 'users.email', 'team_members.role'])
            ->map(fn ($m): array => ['name' => (string) $m->name, 'email' => (string) $m->email, 'role' => (string) $m->role])
            ->all();
    }

    private function memberNames(Team $team): string
    {
        return collect($this->members($team))->map(fn (array $m): string => "{$m['name']} <{$m['email']}>")->implode(', ') ?: '(ninguno)';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'add', 'remove'])->required()->description('"list", "add" or "remove".'),
            'team_key' => $schema->string()->required()->description('Team key (e.g. "ENG") or exact team name.'),
            'user' => $schema->string()->description('add/remove: the person\'s email, or "me".'),
            'role' => $schema->string()->enum(['member', 'lead'])->description('add: team role. Defaults to "member".'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
