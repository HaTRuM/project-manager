<?php

declare(strict_types=1);

namespace App\Modules\Review\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Review\Support\Metrics;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Quality metrics of the workspace (not velocity): deliveries approved, % approved first time, average '
    .'review rounds, median hours from intent to decision, issues reopened after done, and pending reviews. '
    .'`days` window, default 30. Spanish `summary`.'
)]
class MetricsGet extends Tool
{
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        $m = Metrics::for($workspace, max(1, min(365, (int) ($request->get('days') ?? 30))));

        return Response::json(['summary' => Metrics::sentence($m)] + $m);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => $schema->integer()->description('Window in days (default 30).'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
