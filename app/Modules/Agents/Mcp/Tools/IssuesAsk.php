<?php

declare(strict_types=1);

namespace App\Modules\Agents\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Agents\Support\WhoAnswers;
use App\Modules\Issues\Mcp\Tools\ResolvesIssueRefs;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Ask a human about an issue and wait for the answer. Posts your question as an internal comment '
    .'(never shown to the client), marks the issue "waiting for reply" and makes sure the person who '
    .'assigned it (or the creator, or the workspace admins) gets it in their inbox. issues-next will not '
    .'hand you this issue again until a human teammate answers; then it comes back with the answer in its '
    .'comments. Use it for decisions you should not take alone. Pass `identifier` (e.g. "LAM-275").'
)]
class IssuesAsk extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $validator = Validator::make($request->all(), [
            'identifier' => 'required|string|max:255',
            'question' => 'required|string|max:10000',
        ]);
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }
        $data = $validator->validated();

        [$issue, $error] = $this->resolveIssueRef($workspace, $data['identifier'], null);
        if ($issue === null) {
            return Response::error((string) $error);
        }
        $issue = Issue::query()->with('team:id,key')->findOrFail($issue->getKey());
        $user = auth()->user();

        $notified = DB::transaction(function () use ($issue, $user, $data): array {
            Comment::query()->create([
                'issue_id' => $issue->id,
                'user_id' => $user->getKey(),
                'body' => $data['question'],
                'visibility' => 'internal',
                'is_question' => true,
            ]);
            $issue->forceFill(['waiting_reply_since' => now()])->saveQuietly();

            return WhoAnswers::subscribe($issue, (int) $user->getKey());
        });

        $identifier = $issue->identifier();

        return Response::json([
            'identifier' => $identifier,
            'waiting' => true,
            'notified' => $notified,
            'summary' => "Pregunta enviada en {$identifier}".($notified !== [] ? ' a '.implode(', ', $notified) : '')
                .'. Te devolveré esta tarea con issues-next cuando respondan; mientras, pide otra.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Issue id, e.g. "LAM-275".')->required(),
            'question' => $schema->string()->description('Your question, in Spanish, self-contained: what you need decided and the options you see.')->required(),
            'workspace_slug' => $schema->string(),
        ];
    }
}
