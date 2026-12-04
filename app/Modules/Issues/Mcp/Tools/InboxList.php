<?php

declare(strict_types=1);

namespace App\Modules\Issues\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Support\InboxFeed;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Personal inbox: what OTHER people and agents did on issues the caller created, is assigned to, '
    .'commented on or follows — one entry per issue with `what` happened (Spanish), the actor, a comment '
    .'snippet, how many changes and whether it is unread. The caller\'s own changes never appear.'
)]
class InboxList extends Tool
{
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error('No active workspace.');
        }
        $userId = (int) (auth()->user()?->getAuthIdentifier() ?? 0);
        if ($userId === 0) {
            return Response::error('Unauthenticated.');
        }

        $feed = collect(app(InboxFeed::class)->for(auth()->user(), $workspace))->map(fn (array $e): array => [
            'identifier' => $e['issue']->identifier(),
            'title' => $e['issue']->title,
            'state' => $e['issue']->workflowState?->name,
            'actor' => $e['actor']?->name,
            'what' => $e['summary'],
            'snippet' => $e['snippet'],
            'changes' => $e['count'],
            'unread' => $e['unread'],
            'occurred_at' => $e['occurred_at']->toIso8601String(),
        ])->take(30)->values()->all();
        $unread = count(array_filter($feed, fn (array $e): bool => $e['unread']));

        return Response::json([
            'summary' => $feed === [] ? 'Nada nuevo en la bandeja.' : "{$unread} sin leer de ".count($feed).' tareas con novedades.',
            'count' => count($feed),
            'feed' => $feed,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace_slug' => $schema->string(),
        ];
    }
}
