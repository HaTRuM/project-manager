<?php

declare(strict_types=1);

namespace App\Modules\Agents\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Models\User;
use App\Modules\Agents\Support\AgentQueue;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'The AI agents of the workspace (Claude Code, Grok…): name, what they do, when they last connected, '
    .'and their queue — issues queued, in progress and waiting for a human reply. To hand work to an agent, '
    .'assign the issue to it by name (issues-update assignee="Claude Code"); it picks it up with issues-next. '
    .'Agents plan for each other too: issues-handoff passes work on with a note, agents-queue-order sets the order. '
    .'Starts with a Spanish `summary`.'
)]
class AgentsList extends Tool
{
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $queue = app(AgentQueue::class);
        $agents = User::query()
            ->where('is_agent', true)
            ->whereNull('disabled_at')
            ->whereIn('id', WorkspaceMember::query()->where('workspace_id', $workspace->id)->select('user_id'))
            ->with('agentProfile')
            ->orderBy('name')
            ->get()
            ->map(fn (User $a): array => [
                'name' => $a->name,
                'description' => $a->agentProfile?->description,
                'last_seen_at' => $a->last_seen_at?->toIso8601String(),
                'webhook' => filled($a->agentProfile?->webhook_url),
                'queued' => $queue->queued($workspace, $a->id)->map->identifier()->values()->all(),
                'working' => $queue->working($workspace, $a->id)->map->identifier()->values()->all(),
                'waiting_for_reply' => $queue->waiting($workspace, $a->id)->map->identifier()->values()->all(),
                'in_review' => $queue->inReview($workspace, $a->id)->map->identifier()->values()->all(),
            ])->all();

        $summary = $agents === [] ? 'No hay agentes en este espacio. Se crean en Ajustes → Agentes.'
            : implode('; ', array_map(fn (array $a): string => "{$a['name']}: ".count($a['working']).' en curso, '
                .count($a['queued']).' en cola, '.count($a['waiting_for_reply']).' esperando respuesta', $agents)).'.';

        return Response::json(['summary' => $summary, 'agents' => $agents]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['workspace_slug' => $schema->string()];
    }
}
