<?php

declare(strict_types=1);

namespace App\Modules\Changes\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Changes\Support\ChangeQueries;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'The change map of the workspace, from GitHub pull requests: collisions (open PRs touching the same '
    .'files, with their issues) and activity by module over `days` (default 30): PRs, open ones, files, lines, '
    .'share of test files and PRs that changed code without tests. Tells you if GitHub is not connected yet. '
    .'Spanish `summary`.'
)]
class ChangesMap extends Tool
{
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
        $m = ChangeQueries::map($workspace, max(1, min(180, (int) ($request->get('days') ?? 30))));

        $summary = ! $m['status']['connected']
            ? 'GitHub no está conectado a este espacio de trabajo: el mapa de cambios no tiene datos. Se conecta en Ajustes del espacio → GitHub.'
            : ($m['prs']['total'] === 0
                ? "No hay PR en los últimos {$m['days']} días en los {$m['status']['repos']} repos conectados."
                : "Últimos {$m['days']} días: {$m['prs']['total']} PR ({$m['prs']['open']} abiertas) en ".count($m['modules']).' módulos. '
                    .(count($m['collisions']) > 0 ? count($m['collisions']).' choque(s) entre ramas abiertas. ' : 'Sin choques entre ramas abiertas. ')
                    .'Más movimiento: '.collect($m['modules'])->take(3)->pluck('module')->implode(', ').'.');

        return Response::json(['summary' => $summary] + $m);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => $schema->integer()->description('Window in days (default 30).'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
