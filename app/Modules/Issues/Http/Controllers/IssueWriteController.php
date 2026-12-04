<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Controllers;

use App\Modules\Clients\Support\PackageGate;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssueActivityRecorder;
use App\Modules\Teams\Models\Team;
use App\Modules\Teams\Models\WorkflowState;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Support\WorkspaceRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Mutations on issues from the repo-style UI: create + partial update.
 *
 * No granular permissions yet — workspace membership is enforced upstream
 * by ResolveWorkspace + the auth middleware. We accept whichever fields
 * the client sends and ignore the rest. Activity logging (and the
 * notifications / Telegram feed it drives) lives in IssueActivityRecorder so
 * the MCP tools produce identical rows.
 */
final class IssueWriteController
{
    public function __construct(
        private readonly IssueActivityRecorder $recorder,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $workspace = $this->workspace();
        $user = $request->user();
        if ($user === null) {
            abort(401);
        }

        $teamKey = $request->validate(['team_key' => 'required|string|max:16'])['team_key'];

        $team = Team::query()
            ->where('workspace_id', $workspace->id)
            ->where('key', strtoupper($teamKey))
            ->first();
        if ($team === null) {
            throw new NotFoundHttpException('Team not found.');
        }

        $scoped = $this->scopedRules($workspace, $team);

        $data = $request->validate([
            'title' => 'required|string|max:500',
            'team_key' => 'required|string|max:16',
            'state_id' => ['nullable', 'integer', $scoped['state']],
            'priority' => 'nullable|integer|min:0|max:4',
            'description' => 'nullable|string',
            'project_id' => ['nullable', 'integer', $scoped['project']],
            'cycle_id' => ['nullable', 'integer', $scoped['cycle']],
            'assignee_user_id' => ['nullable', 'integer', $scoped['assignee']],
        ]);

        $stateId = $data['state_id'] ?? null;
        if ($stateId === null) {
            $stateId = (int) WorkflowState::query()
                ->where('team_id', $team->id)
                ->orderBy('position')
                ->value('id');
        }

        $issue = DB::transaction(function () use ($team, $workspace, $user, $stateId, $data): Issue {
            $next = $team->claimNextIssueNumber();

            $issue = Issue::create([
                'workspace_id' => $workspace->id,
                'team_id' => $team->id,
                'project_id' => $data['project_id'] ?? null,
                'cycle_id' => $data['cycle_id'] ?? null,
                'number' => $next,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'workflow_state_id' => $stateId,
                'priority' => $data['priority'] ?? 0,
                'assignee_user_id' => $data['assignee_user_id'] ?? null,
                'creator_user_id' => $user->getKey(),
            ]);

            $this->recorder->created($issue, (int) $user->getKey());

            return $issue;
        });

        return redirect()->route('issues.show', [
            'identifier' => $team->key.'-'.$issue->number,
        ]);
    }

    public function update(Request $request, string $identifier): RedirectResponse
    {
        $issue = $this->resolveIssue($identifier);
        $scoped = $this->scopedRules($this->workspace(), $issue->team()->firstOrFail());

        $data = $request->validate([
            'title' => 'sometimes|required|string|max:500',
            'description' => 'sometimes|nullable|string',
            'client_summary' => 'sometimes|nullable|string|max:20000',
            'workflow_state_id' => 'sometimes|integer|exists:workflow_states,id',
            'priority' => 'sometimes|integer|min:0|max:4',
            'assignee_user_id' => ['sometimes', 'nullable', 'integer', $scoped['assignee']],
            'project_id' => ['sometimes', 'nullable', 'integer', $scoped['project']],
            'cycle_id' => ['sometimes', 'nullable', 'integer', $scoped['cycle']],
            'estimate' => 'sometimes|nullable|numeric|min:0',
            'appetite' => 'sometimes|nullable|string|in:tarde,dia,semana',
            'due_date' => 'sometimes|nullable|date',
            'labels' => 'sometimes|array',
            'labels.*' => ['integer', $scoped['label']],
            'parent_issue_id' => ['sometimes', 'nullable', 'integer'],
        ], [], ['parent_issue_id' => 'épica']);

        if (array_key_exists('parent_issue_id', $data) && $data['parent_issue_id'] !== null) {
            $this->ensureValidParent($issue, (int) $data['parent_issue_id']);
        }

        $labels = $data['labels'] ?? null;
        unset($data['labels']);

        $snapshot = $this->recorder->snapshot($issue);

        if (array_key_exists('workflow_state_id', $data)) {
            $newState = WorkflowState::query()->find($data['workflow_state_id']);
            if ($newState === null || (int) $newState->team_id !== (int) $issue->team_id) {
                abort(422, 'El estado no es válido para este equipo.');
            }
            $type = $newState->type;
            if ($type === 'started' && $issue->started_at === null) {
                $data['started_at'] = now();
            }
            if ($type === 'completed') {
                $data['completed_at'] = now();
            } elseif ($type === 'canceled') {
                $data['canceled_at'] = now();
            }
        }

        // Offer packages: dependencies decide what can be scheduled.
        PackageGate::ensureCanSchedule(
            $issue,
            entersSprint: array_key_exists('cycle_id', $data) && $data['cycle_id'] !== null
                && (int) $data['cycle_id'] !== (int) $issue->cycle_id,
            starts: isset($type) && $type === 'started' && $issue->workflowState?->type !== 'started',
            errorKey: array_key_exists('cycle_id', $data) ? 'cycle_id' : 'workflow_state_id',
        );

        DB::transaction(function () use ($issue, $data, $labels, $snapshot, $request): void {
            $issue->fill($data)->save();

            if (is_array($labels)) {
                $issue->labels()->sync($labels);
            }

            $this->recorder->record(
                $issue->fresh(['labels']),
                $snapshot['before'],
                $snapshot['labelIds'],
                $request->user()?->getKey(),
            );
        });

        return back();
    }

    public function archive(Request $request, string $identifier): RedirectResponse
    {
        $issue = $this->resolveIssue($identifier);
        $issue->forceFill(['archived_at' => now()])->save();

        $this->recorder->archived($issue, $request->user()?->getKey(), true);

        return redirect()->route('issues.index', [
            'team' => $issue->team()->value('key'),
        ]);
    }

    public function unarchive(Request $request, string $identifier): RedirectResponse
    {
        $issue = $this->resolveIssue($identifier);
        $issue->forceFill(['archived_at' => null])->save();

        $this->recorder->archived($issue, $request->user()?->getKey(), false);

        return back();
    }

    public function destroy(Request $request, string $identifier): RedirectResponse
    {
        WorkspaceRole::ensureEditor($this->workspace(), 'Los invitados no pueden eliminar tareas.');
        $issue = $this->resolveIssue($identifier);
        $teamKey = $issue->team()->value('key');
        $issue->delete();

        return redirect()->route('issues.index', ['team' => $teamKey]);
    }

    /**
     * `exists` rules restricted to the issue's workspace and team, so a form
     * post cannot attach another workspace's project / cycle / label / state
     * or assign someone outside the workspace. Mirrors the MCP resolvers
     * (ResolvesWorkspace::resolveWorkspaceMember, ResolvesIssueRefs).
     *
     * @return array{state: Exists, project: Exists, cycle: Exists, label: Exists, assignee: Exists}
     */
    private function scopedRules(Workspace $workspace, Team $team): array
    {
        return [
            'state' => Rule::exists('workflow_states', 'id')->where('team_id', $team->id),
            'project' => Rule::exists('projects', 'id')
                ->where('workspace_id', $workspace->id)
                ->whereNull('deleted_at'),
            'cycle' => Rule::exists('cycles', 'id')->where('team_id', $team->id),
            'label' => Rule::exists('labels', 'id')->where('team_id', $team->id),
            'assignee' => Rule::exists('workspace_members', 'user_id')->where('workspace_id', $workspace->id),
        ];
    }

    private function resolveIssue(string $identifier): Issue
    {
        if (preg_match('/^([A-Za-z]+)-(\d+)$/', $identifier, $m) !== 1) {
            throw new NotFoundHttpException('Invalid issue identifier.');
        }

        $workspace = $this->workspace();
        $team = Team::query()
            ->where('workspace_id', $workspace->id)
            ->where('key', strtoupper($m[1]))
            ->first();
        if ($team === null) {
            throw new NotFoundHttpException('Team not found.');
        }

        $issue = Issue::query()
            ->where('team_id', $team->id)
            ->where('number', (int) $m[2])
            ->first();
        if ($issue === null) {
            throw new NotFoundHttpException('Issue not found.');
        }

        return $issue;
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

    /**
     * An épica (parent) must be another live issue of the same workspace,
     * and never one of the issue's own descendants.
     */
    private function ensureValidParent(Issue $issue, int $parentId): void
    {
        $fail = fn (string $msg) => throw ValidationException::withMessages(['parent_issue_id' => $msg]);

        if ($parentId === (int) $issue->id) {
            $fail('Una tarea no puede ser su propia épica.');
        }

        $parent = Issue::query()->withoutGlobalScopes()
            ->where('workspace_id', $issue->workspace_id)
            ->whereNull('deleted_at')
            ->find($parentId);
        if ($parent === null) {
            $fail('Esa épica no existe en este espacio de trabajo.');
        }

        // Walk up from the new parent: reaching this issue means a cycle.
        $seen = [];
        $cursor = $parent;
        while ($cursor !== null && ! isset($seen[$cursor->id])) {
            if ((int) $cursor->id === (int) $issue->id) {
                $fail('Esa tarea ya cuelga de esta; no puede ser su épica.');
            }
            $seen[$cursor->id] = true;
            $cursor = $cursor->parent_issue_id === null ? null
                : Issue::query()->withoutGlobalScopes()->find($cursor->parent_issue_id);
        }
    }
}
