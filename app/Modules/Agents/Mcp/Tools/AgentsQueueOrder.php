<?php

declare(strict_types=1);

namespace App\Modules\Agents\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Models\User;
use App\Modules\Agents\Support\Handoff;
use App\Modules\Issues\Mcp\Tools\ResolvesIssueRefs;
use App\Modules\Issues\Models\Issue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Plan a teammate\'s queue: the order in which an agent (or person) will pick up their not-started '
    .'issues with issues-next. Pass `owner` and `order`, a list of identifiers first to last. Priority still '
    .'goes first (urgent before low): change it with issues-update. Issues not in that queue are reported '
    .'in `skipped`; to move work between queues use issues-handoff.'
)]
class AgentsQueueOrder extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace)) !== null) {
            return Response::error($refusal);
        }
        $ownerId = $this->resolveWorkspaceMember((string) $request->get('owner'), $workspace, (int) auth()->id());
        if (! is_int($ownerId)) {
            return Response::error('No encuentro a "'.$request->get('owner').'" en el espacio.');
        }
        $refs = array_slice(array_values(array_filter((array) $request->get('order'), 'is_string')), 0, 100);
        if ($refs === []) {
            return Response::error('Pasa `order`: los identificadores en el orden en que deben cogerse.');
        }

        $issues = [];
        $unknown = [];
        foreach ($refs as $ref) {
            [$issue] = $this->resolveIssueRef($workspace, $ref, null);
            $issue === null ? $unknown[] = $ref : $issues[] = Issue::query()->with(['team:id,key', 'workflowState'])->find($issue->getKey());
        }
        $owner = User::query()->findOrFail($ownerId);
        $res = Handoff::order($workspace, $owner, $issues);

        return Response::json($res + [
            'unknown' => $unknown,
            'summary' => 'Cola de '.$owner->name.': '.implode(' → ', $res['ordered'])
                .($res['skipped'] !== [] ? '. No están en su cola: '.implode(', ', $res['skipped']) : '').'.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'owner' => $schema->string()->description('Whose queue: agent or person name, email or "me".')->required(),
            'order' => $schema->array()->items($schema->string())->description('Issue ids, first to pick up first.')->required(),
            'workspace_slug' => $schema->string(),
        ];
    }
}
