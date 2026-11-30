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
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Convenience over issues.update — transition an issue to a state by '
    .'name (case-insensitive). Auto-sets started_at/completed_at/canceled_at.'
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
            ->first();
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
            'identifier' => $team->key.'-'.$issue->number,
            'state' => $newState->name,
            'state_type' => $newState->type,
        ]);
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
