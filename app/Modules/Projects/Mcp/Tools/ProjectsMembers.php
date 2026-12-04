<?php

declare(strict_types=1);

namespace App\Modules\Projects\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Models\User;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\ProjectActivity;
use App\Modules\Projects\Models\ProjectMember;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Add a person to a project team or take them off it. `user` is "me", an email or a numeric user id, '
    .'and must be a member of the workspace. action="add" (role "contributor" by default, or "lead"; '
    .'adding someone already there changes nothing) or action="remove". Returns the project members after '
    .'the change. The project lead itself is set with `projects-update` (lead).'
)]
class ProjectsMembers extends Tool
{
    use ResolvesProjectRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        [$project, $error] = $this->resolveProjectRef($workspace, $request->get('project'));
        if ($project === null) {
            return Response::error((string) $error);
        }

        $action = $request->get('action');
        if (! in_array($action, ['add', 'remove'], true)) {
            return Response::error('`action` debe ser "add" o "remove".');
        }
        $role = $request->get('role') ?? 'contributor';
        if (! in_array($role, ['lead', 'contributor'], true)) {
            return Response::error('`role` debe ser "lead" o "contributor".');
        }

        $reference = trim((string) $request->get('user', ''));
        if ($reference === '') {
            return Response::error('Falta `user`: "me", su email o su id.');
        }
        $userId = $this->resolveWorkspaceMember($reference, $workspace, (int) auth()->id());
        if ($userId === false || $userId === null) {
            return Response::error("«{$reference}» no es miembro de este espacio de trabajo.");
        }
        $person = User::query()->find($userId);

        if ($action === 'add') {
            $created = DB::transaction(function () use ($project, $userId, $role, $person): bool {
                $member = ProjectMember::query()->firstOrCreate(
                    ['project_id' => $project->id, 'user_id' => $userId],
                    ['role' => $role],
                );
                if ($member->wasRecentlyCreated) {
                    $this->log($project, 'member_added', $userId, $person?->name);
                }

                return $member->wasRecentlyCreated;
            });
            $summary = $created
                ? "{$person?->name} se une a «{$project->name}»."
                : "{$person?->name} ya estaba en «{$project->name}»; no cambia nada.";
        } else {
            $deleted = DB::transaction(function () use ($project, $userId, $person): int {
                $deleted = ProjectMember::query()->where('project_id', $project->id)->where('user_id', $userId)->delete();
                if ($deleted > 0) {
                    $this->log($project, 'member_removed', $userId, $person?->name);
                }

                return $deleted;
            });
            $summary = $deleted > 0
                ? "{$person?->name} sale de «{$project->name}»."
                : "{$person?->name} no estaba en «{$project->name}»; no cambia nada.";
        }

        return Response::json([
            'summary' => $summary,
            'project_slug' => $project->slug,
            'members' => ProjectMember::query()->where('project_id', $project->id)->with('user:id,name,email')->orderBy('id')->get()
                ->map(fn (ProjectMember $m): array => ['name' => $m->user?->name, 'email' => $m->user?->email, 'role' => $m->role])
                ->values()->all(),
        ]);
    }

    private function log(Project $project, string $kind, int $userId, ?string $name): void
    {
        ProjectActivity::create([
            'project_id' => $project->id,
            'actor_user_id' => auth()->id(),
            'kind' => $kind,
            'payload' => ['user_id' => $userId, 'user_name' => $name],
            'occurred_at' => now(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project slug or name.')->required(),
            'action' => $schema->string()->enum(['add', 'remove'])->required(),
            'user' => $schema->string()->description('"me", email or numeric user id of a workspace member.')->required(),
            'role' => $schema->string()->enum(['contributor', 'lead'])->description('add only; default contributor.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
