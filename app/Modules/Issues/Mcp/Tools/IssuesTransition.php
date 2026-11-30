<?php

declare(strict_types=1);

namespace App\Modules\Issues\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Support\PackageGate;
use App\Modules\Issues\Support\IssueActivityRecorder;
use App\Modules\Teams\Models\Team;
use App\Modules\Teams\Models\WorkflowState;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Move an issue to another workflow state ("mark as done", "start it"). `to` is the team\'s state '
    .'name (case-insensitive) or a spoken Spanish word: hecha/terminada, en curso, pendiente, backlog, '
    .'por revisar, cancelada. Auto-sets started_at/completed_at/canceled_at. Find the issue by '
    .'`identifier` (LAM-275) or `query` (title words). Refuses to start a task whose client package is blocked.'
)]
class IssuesTransition extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $data = Validator::make($request->all(), [
            'identifier' => 'nullable|string|max:255|required_without:query',
            'query' => 'nullable|string|max:255',
            'to' => 'required|string|max:64',
        ])->validate();

        [$issue, $refError] = $this->resolveIssueRef($workspace, $data['identifier'] ?? null, $data['query'] ?? null);
        if ($issue === null) {
            return Response::error((string) $refError);
        }
        $team = Team::query()->findOrFail($issue->team_id);

        $newState = WorkflowState::query()
            ->where('team_id', $team->id)
            ->whereRaw('LOWER(name) = ?', [strtolower($data['to'])])
            ->first() ?? $this->stateBySpokenWord($team->id, $data['to']);
        if ($newState === null) {
            $available = WorkflowState::query()
                ->where('team_id', $team->id)
                ->orderBy('position')
                ->pluck('name')
                ->all();

            return Response::error("State '{$data['to']}' not found. Available: ".implode(', ', $available));
        }

        $changes = ['workflow_state_id' => $newState->id];
        if ($newState->type === 'started' && $issue->started_at === null) {
            $changes['started_at'] = now();
        } elseif ($newState->type === 'completed') {
            $changes['completed_at'] = now();
        } elseif ($newState->type === 'canceled') {
            $changes['canceled_at'] = now();
        }

        $blocked = PackageGate::blockReason(
            $issue,
            entersSprint: false,
            starts: $newState->type === 'started' && $issue->workflowState?->type !== 'started',
        );
        if ($blocked !== null) {
            return Response::error($blocked);
        }

        $recorder = app(IssueActivityRecorder::class);
        $snapshot = $recorder->snapshot($issue);

        $issue->fill($changes)->save();

        $recorder->record(
            $issue->fresh(['labels']),
            $snapshot['before'],
            $snapshot['labelIds'],
            auth()->id(),
        );

        return Response::json([
            'summary' => "{$team->key}-{$issue->number} «{$issue->title}» pasa a {$newState->name}.",
            'identifier' => $team->key.'-'.$issue->number,
            'state' => $newState->name,
            'state_type' => $newState->type,
        ]);
    }

    /**
     * Voice clients say the Spanish UI word ("hecha", "en curso") while
     * teams keep their own state names. Map the word to a state type and
     * take the team's first state of that type.
     */
    private function stateBySpokenWord(int $teamId, string $word): ?WorkflowState
    {
        $type = match (Str::lower(Str::ascii(trim($word)))) {
            'hecho', 'hecha', 'terminado', 'terminada', 'completado', 'completada', 'finalizado', 'finalizada', 'cerrado', 'cerrada', 'done', 'completed' => 'completed',
            'en curso', 'empezado', 'empezada', 'iniciado', 'iniciada', 'en progreso', 'started', 'in progress' => 'started',
            'pendiente', 'por hacer', 'todo', 'unstarted' => 'unstarted',
            'backlog' => 'backlog',
            'por revisar', 'triage' => 'triage',
            'cancelado', 'cancelada', 'canceled', 'cancelled' => 'canceled',
            default => null,
        };

        return $type === null ? null : WorkflowState::query()
            ->where('team_id', $teamId)
            ->where('type', $type)
            ->orderBy('position')
            ->first();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Issue id (e.g. "LAM-275"). Omit it and pass `query` when you only know words of the title.'),
            'query' => $schema->string()->description('Words from the issue title (accents and case ignored); several matches return a list to choose from.'),
            'to' => $schema->string()->required()->description('Target state name (e.g. "Todo", "In Progress", "Done").'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
