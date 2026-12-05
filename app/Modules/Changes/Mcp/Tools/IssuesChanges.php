<?php

declare(strict_types=1);

namespace App\Modules\Changes\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Changes\Support\ChangeQueries;
use App\Modules\Issues\Mcp\Tools\ResolvesIssueRefs;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'What an issue really touched, from its linked GitHub pull requests: modules and files changed, test '
    .'files touched (and `untested`: code changed without any test), and collisions — other open PRs that '
    .'touch the same files, with their issues (variants of the same intent are not collisions). Use it to '
    .'review a delivery and decide which tests to run. Spanish `summary`.'
)]
class IssuesChanges extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        // It lists PRs and issues across every project: members only.
        if (($refusal = $this->roleRefusal($workspace)) !== null) {
            return Response::error($refusal);
        }
        [$issue, $error] = $this->resolveIssueRef($workspace, $request->get('identifier'), $request->get('query'));
        if ($issue === null) {
            return Response::error((string) $error);
        }

        $c = ChangeQueries::forIssue($issue, $workspace);
        $id = $issue->identifier();
        $summary = $c['prs'] === []
            ? "{$id} no tiene ninguna PR enlazada; sin PR no sé qué tocó."
            : "{$id}: ".count($c['prs']).' PR, '.$c['files'].' ficheros en '.count($c['modules']).' módulos ('
                .collect($c['modules'])->take(4)->pluck('module')->implode(', ').'). '
                .($c['untested'] ? 'Cambia código sin tocar ningún test. ' : count($c['tests']).' ficheros de test tocados. ')
                .($c['collisions'] !== [] ? 'Choca con '.count($c['collisions']).' PR abierta(s).' : 'Sin choques con otras ramas abiertas.')
                .($c['pending'] ? ' (Aún leyendo ficheros de alguna PR.)' : '');

        return Response::json(['identifier' => $id, 'summary' => $summary] + $c);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Issue id, e.g. "LAM-275".'),
            'query' => $schema->string()->description('Title words when you do not know the id.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
