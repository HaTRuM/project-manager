<?php

declare(strict_types=1);

namespace App\Modules\Review\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Mcp\Tools\ResolvesIssueRefs;
use App\Modules\Review\Support\Ideas;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Decide on a pending idea. People only. decision: "tarea" (goes to Pendiente), "historia" '
    .'(user story, goes to the Backlog) or "descartar" (cancelled; give the reason so agents learn).'
)]
class IdeasDecide extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (auth()->user()?->isAgent()) {
            return Response::error('Las ideas las decide una persona. Tú propones con ideas-propose.');
        }
        if (($refusal = $this->roleRefusal($workspace)) !== null) {
            return Response::error($refusal);
        }
        $decision = (string) $request->get('decision');
        if (! in_array($decision, ['tarea', 'historia', 'descartar'], true)) {
            return Response::error('decision es "tarea", "historia" o "descartar".');
        }
        [$issue, $error] = $this->findIssueByIdentifier($workspace, (string) $request->get('identifier'));
        if ($issue === null) {
            return Response::error((string) $error);
        }
        if (! Ideas::isIdea($issue) || $issue->workflowState?->type !== 'triage') {
            return Response::error("{$issue->identifier()} no es una idea pendiente.");
        }

        $decision === 'descartar'
            ? Ideas::discard($issue, auth()->user(), $request->get('reason'))
            : Ideas::accept($issue, auth()->user(), $decision);

        return Response::json([
            'identifier' => $issue->identifier(),
            'summary' => match ($decision) {
                'tarea' => "{$issue->identifier()} entra como tarea, en Pendiente.",
                'historia' => "{$issue->identifier()} entra como historia de usuario, en el Backlog.",
                default => "{$issue->identifier()} descartada.",
            },
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Idea identifier, e.g. "LAM-40".')->required(),
            'decision' => $schema->string()->enum(['tarea', 'historia', 'descartar'])->required(),
            'reason' => $schema->string()->description('Why it is discarded.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
