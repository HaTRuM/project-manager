<?php

declare(strict_types=1);

namespace App\Modules\Issues\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Models\Client;
use App\Modules\Issues\Models\Comment;
use App\Modules\Projects\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Post a markdown comment on an issue as the authenticated user. Comments are INTERNAL by default '
    .'(only the team sees them). Pass `visibility: "client"` only when the user explicitly wants to '
    .'answer or inform the client: the comment then appears in the client portal of the issue\'s '
    .'project. Find the issue by `identifier` (LAM-275) or by `query` (words of its title).'
)]
class IssuesComment extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        $user = auth()->user();
        if ($user === null) {
            return Response::error('Unauthenticated.');
        }

        $data = Validator::make($request->all(), [
            'identifier' => 'nullable|string|max:255|required_without:query',
            'query' => 'nullable|string|max:255',
            'body' => 'required|string|max:20000',
            'visibility' => 'nullable|string|in:internal,client',
        ])->validate();

        [$issue, $error] = $this->resolveIssueRef($workspace, $data['identifier'] ?? null, $data['query'] ?? null);
        if ($issue === null) {
            return Response::error((string) $error);
        }

        $identifier = $this->issueIdentifier($issue);
        $visibility = $data['visibility'] ?? 'internal';

        $client = null;
        if ($visibility === 'client') {
            $clientId = $issue->project_id === null ? null
                : Project::query()->whereKey($issue->project_id)->value('client_id');
            $client = $clientId === null ? null : Client::query()->find($clientId);

            if ($client === null) {
                return Response::error("{$identifier} no pertenece a ningún proyecto de cliente: nadie lo vería en el portal. Publícalo como interno.");
            }
            if ($issue->archived_at !== null) {
                return Response::error("{$identifier} está archivada y el cliente no la ve. Desarchívala antes de escribirle.");
            }
        }

        $comment = Comment::create([
            'issue_id' => $issue->id,
            'user_id' => $user->getAuthIdentifier(),
            'parent_comment_id' => null,
            'body' => $data['body'],
            'visibility' => $visibility,
        ]);

        return Response::json([
            'summary' => $client !== null
                ? "Comentario publicado en {$identifier} y visible para el cliente {$client->displayName()}."
                : "Comentario interno publicado en {$identifier}.",
            'comment_id' => $comment->id,
            'identifier' => $identifier,
            'title' => $issue->title,
            'visibility' => $visibility,
            'client' => $client?->displayName(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Issue id (e.g. "LAM-275"). Omit it and pass `query` when you only know words of the title.'),
            'query' => $schema->string()->description('Words from the issue title (accents and case ignored); several matches return a list to choose from.'),
            'body' => $schema->string()->required()->description('Markdown body of the comment.'),
            'visibility' => $schema->string()->enum(['internal', 'client'])->description(
                '"internal" (default): only the team sees it. "client": the client of the issue\'s project sees it in the portal.'
            ),
            'workspace_slug' => $schema->string(),
        ];
    }
}
