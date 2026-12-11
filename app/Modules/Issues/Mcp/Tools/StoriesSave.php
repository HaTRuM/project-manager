<?php

declare(strict_types=1);

namespace App\Modules\Issues\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssueActivityRecorder;
use App\Modules\Issues\Support\IssueFamily;
use App\Modules\Projects\Models\Project;
use App\Modules\Review\Support\Ideas;
use App\Modules\Teams\Models\WorkflowState;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Create or update a user story (historia de usuario) and put many tasks under it in ONE call. Clients '
    .'see stories, not tasks: in their portal and offers each story shows its title, `client_summary` and '
    .'progress from its tasks, which stay folded. Use it to organise a project with many loose tasks: one '
    .'story per thing the client gets, 3 to 12 tasks each. `epic` is optional and groups stories by area. '
    .'Tasks move from wherever they were; the response says from where.'
)]
class StoriesSave extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request, IssueActivityRecorder $recorder): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace)) !== null) {
            return Response::error($refusal);
        }
        $v = Validator::make($request->all(), [
            'story' => 'nullable|string|max:32',
            'project_slug' => 'required_without:story|nullable|string|max:200',
            'team_key' => 'nullable|string|max:16',
            'title' => 'required_without:story|nullable|string|max:500',
            'client_summary' => 'required_without:story|nullable|string|max:20000',
            'epic' => 'nullable|string|max:32',
            'tasks' => 'nullable|array|max:200',
            'tasks.*' => 'string|max:32',
        ]);
        if ($v->fails()) {
            return Response::error($v->errors()->first());
        }
        $data = $v->validated();
        $userId = (int) auth()->id();

        // Everything is resolved before anything is written.
        $story = null;
        $team = null;
        if (filled($data['story'] ?? null)) {
            [$story, $error] = $this->findIssueByIdentifier($workspace, $data['story']);
            if ($story === null) {
                return Response::error((string) $error);
            }
            if ($story->project_id === null) {
                return Response::error('Esa historia no está en ningún proyecto. Asígnale uno con issues-update.');
            }
            $projectId = (int) $story->project_id;
        } else {
            $project = Project::query()->where('workspace_id', $workspace->id)->where('slug', $data['project_slug'])->first();
            if ($project === null) {
                return Response::error("No hay ningún proyecto «{$data['project_slug']}». Mira projects-list.");
            }
            $projectId = (int) $project->id;
        }

        $tasks = [];
        foreach (array_unique($data['tasks'] ?? []) as $reference) {
            [$task, $error] = $this->findIssueByIdentifier($workspace, $reference);
            if ($task === null) {
                return Response::error("{$error} No se ha cambiado nada.");
            }
            if ((int) $task->project_id !== $projectId) {
                return Response::error("{$this->issueIdentifier($task)} es de otro proyecto. No se ha cambiado nada.");
            }
            if ($task->variant_label !== null) {
                return Response::error("{$this->issueIdentifier($task)} es una variante: mueve la tarea de la que sale. No se ha cambiado nada.");
            }
            if ($story !== null && ($refusal = IssueFamily::parentRefusal($task, (int) $story->id)) !== null) {
                return Response::error("{$this->issueIdentifier($task)}: {$refusal} No se ha cambiado nada.");
            }
            $tasks[] = $task;
        }

        $epic = null;
        if (filled($data['epic'] ?? null)) {
            [$epic, $error] = $this->findIssueByIdentifier($workspace, $data['epic']);
            if ($epic === null) {
                return Response::error((string) $error);
            }
            if ((int) $epic->project_id !== $projectId) {
                return Response::error('Esa épica es de otro proyecto. No se ha cambiado nada.');
            }
            if ($story !== null && ($refusal = IssueFamily::parentRefusal($story, (int) $epic->id)) !== null) {
                return Response::error($refusal);
            }
            $chain = [(int) $epic->id, ...IssueFamily::above((int) $epic->id)];
            foreach ($tasks as $task) {
                if (in_array((int) $task->id, $chain, true)) {
                    return Response::error("{$this->issueIdentifier($task)} está por encima de la historia; no puede ir también dentro.");
                }
            }
        }

        if ($story === null) {
            [$team, $error] = isset($tasks[0]) && blank($data['team_key'] ?? null)
                ? [$tasks[0]->team()->first(), null]
                : Ideas::teamFor($workspace, $project, $data['team_key'] ?? null);
            if ($team === null) {
                return Response::error((string) $error);
            }
        }

        $created = $story === null;
        $from = [];
        DB::transaction(function () use (&$story, &$from, $created, $workspace, $team, $projectId, $epic, $tasks, $data, $userId, $recorder): void {
            if ($created) {
                $state = WorkflowState::query()->where('team_id', $team->id)
                    ->orderByRaw("CASE type WHEN 'backlog' THEN 0 WHEN 'unstarted' THEN 1 ELSE 2 END")->orderBy('position')->firstOrFail();
                $story = Issue::query()->create([
                    'workspace_id' => $workspace->id,
                    'team_id' => $team->id,
                    'project_id' => $projectId,
                    'number' => $team->claimNextIssueNumber(),
                    'title' => trim($data['title']),
                    'client_summary' => trim($data['client_summary']),
                    'workflow_state_id' => $state->id,
                    'parent_issue_id' => $epic?->id,
                    'priority' => 0,
                    'creator_user_id' => $userId,
                ]);
                $recorder->created($story, $userId);
            } else {
                $this->change($story, array_filter([
                    'title' => isset($data['title']) ? trim($data['title']) : null,
                    'client_summary' => isset($data['client_summary']) ? trim($data['client_summary']) : null,
                    'parent_issue_id' => $epic?->id,
                ], fn ($value): bool => $value !== null), $recorder, $userId);
            }
            $story->labels()->syncWithoutDetaching([Ideas::storyLabel($story->team()->first())->id]);

            $parents = Issue::query()->whereIn('id', array_filter(array_map(fn (Issue $t) => $t->parent_issue_id, $tasks)))->with('team:id,key')->get()->keyBy('id');
            foreach ($tasks as $task) {
                if ((int) $task->parent_issue_id === (int) $story->id) {
                    continue;
                }
                $old = $parents->get($task->parent_issue_id);
                if ($old !== null && $old->id !== $story->parent_issue_id) {
                    $from[$this->issueIdentifier($old)][] = $this->issueIdentifier($task);
                }
                $this->change($task, ['parent_issue_id' => $story->id], $recorder, $userId);
            }
        });

        $identifier = $this->issueIdentifier($story->load('team:id,key'));
        $total = $story->children()->whereNull('variant_label')->count();

        return Response::json([
            'summary' => ($created ? 'Historia creada' : 'Historia actualizada').": {$identifier} «{$story->title}», con {$total} ".($total === 1 ? 'tarea.' : 'tareas.'),
            'identifier' => $identifier,
            'title' => $story->title,
            'client_summary' => $story->client_summary,
            'epic' => $epic !== null ? $this->issueIdentifier($epic) : null,
            'tasks' => $total,
            'moved_from' => $from,
            'warning' => blank($story->client_summary) ? 'No tiene client_summary: el cliente solo verá el título.' : null,
            'url' => '/issues/'.$identifier,
        ]);
    }

    /** @param array<string, mixed> $changes */
    private function change(Issue $issue, array $changes, IssueActivityRecorder $recorder, int $userId): void
    {
        if ($changes === []) {
            return;
        }
        $snapshot = $recorder->snapshot($issue);
        $issue->update($changes);
        $recorder->record($issue->fresh(['labels']), $snapshot['before'], $snapshot['labelIds'], $userId);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'story' => $schema->string()->description('Identifier of an existing story or épica (ENG-12) to update. Omit to create one.'),
            'project_slug' => $schema->string()->description('Required to create.'),
            'title' => $schema->string()->description('What the client gets, in their words: «Pedir cita desde el móvil». No codes or jargon. Required to create.'),
            'client_summary' => $schema->string()->description('2 or 3 sentences THE CLIENT reads: what they will be able to do and why it helps. Required to create.'),
            'epic' => $schema->string()->description('Identifier of the épica (area) that groups this story. Optional.'),
            'tasks' => $schema->array()->items($schema->string())->description('Identifiers of the tasks that go under it: ["ENG-14", "ENG-15"]. Added to the ones it has.'),
            'team_key' => $schema->string()->description('Only to create without tasks in a project with several teams.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
