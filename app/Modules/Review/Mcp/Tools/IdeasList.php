<?php

declare(strict_types=1);

namespace App\Modules\Review\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Review\Support\Ideas;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Ideas proposed for the projects and what was decided: pendiente, tarea, historia or descartada '
    .'(with the reason). Read it before ideas-propose so you do not propose again what was turned down.'
)]
class IdeasList extends Tool
{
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
        $q = Ideas::query($workspace)->with(['team:id,key', 'workflowState', 'labels', 'project:id,name', 'creator:id,name,is_agent']);
        if (filled($request->get('project_slug'))) {
            $project = Project::query()->where('workspace_id', $workspace->id)->where('slug', (string) $request->get('project_slug'))->first();
            if ($project === null) {
                return Response::error('No encuentro ese proyecto.');
            }
            $q->where('project_id', $project->id);
        }
        $status = (string) ($request->get('status') ?? 'todas');
        $ideas = $q->latest('id')->limit(200)->get()->map(fn (Issue $i) => Ideas::present($i))
            ->filter(fn (array $i) => $status === 'todas' || $i['status'] === $status)
            ->map(fn (array $i) => array_merge($i, ['why' => mb_substr($i['why'], 0, 400)]))
            ->values();

        return Response::json(['ideas' => $ideas->all(), 'count' => $ideas->count()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_slug' => $schema->string()->description('Only this project.'),
            'status' => $schema->string()->enum(['todas', 'pendiente', 'tarea', 'historia', 'descartada'])->description('Default: todas.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
