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
    'Pass an issue to another teammate, agent or person (e.g. the analyst finished the analysis and hands '
    .'it to a developer). Reassigns it, puts it back as not started in their queue (`position` top|bottom) '
    .'and posts your `note` as an internal comment: what is done, what is next, where the analysis is. '
    .'Their agent is notified. To split the work into several tasks, issues-create each with `assignee` '
    .'and `parent`. Issues in review or closed cannot be passed.'
)]
class IssuesHandoff extends Tool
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
        $note = trim((string) $request->get('note'));
        if (mb_strlen($note) < 10) {
            return Response::error('Falta la nota de traspaso: qué está hecho y qué toca ahora.');
        }
        [$issue, $error] = $this->resolveIssueRef($workspace, $request->get('identifier'), $request->get('query'));
        if ($issue === null) {
            return Response::error((string) $error);
        }
        $issue = Issue::query()->with(['team:id,key', 'workflowState'])->findOrFail($issue->getKey());
        if (($why = Handoff::check($issue)) !== null) {
            return Response::error($why);
        }
        $toId = $this->resolveWorkspaceMember((string) $request->get('to'), $workspace, (int) auth()->id());
        if (! is_int($toId)) {
            return Response::error('No encuentro a "'.$request->get('to').'" en el espacio. Mira los nombres con agents-list.');
        }
        if ($toId === $issue->assignee_user_id) {
            return Response::error("{$issue->identifier()} ya es de esa persona.");
        }
        $to = User::query()->findOrFail($toId);
        $position = $request->get('position') === 'top' ? 'top' : 'bottom';

        Handoff::pass($issue, auth()->user(), $to, mb_substr($note, 0, 10000), $position);

        return Response::json([
            'identifier' => $issue->identifier(),
            'to' => $to->name,
            'summary' => "{$issue->identifier()} pasa a {$to->name}".($position === 'top' ? ', la primera de su cola.' : ', al final de su cola.'),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Issue id, e.g. "LAM-4".'),
            'query' => $schema->string()->description('Title words when you do not know the id.'),
            'to' => $schema->string()->description('Agent or person name ("Desarrollo", "Marco"), email or "me".')->required(),
            'note' => $schema->string()->description('Handoff note in Spanish: what is done, what is next, links to the analysis.')->required(),
            'position' => $schema->string()->enum(['top', 'bottom'])->description('Where in their queue (default bottom).'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
