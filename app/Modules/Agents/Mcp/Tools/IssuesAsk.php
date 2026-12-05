<?php

declare(strict_types=1);

namespace App\Modules\Agents\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Mcp\Tools\ResolvesIssueRefs;
use App\Modules\Issues\Models\Issue;
use App\Modules\Review\Support\Questions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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
    .'comments. Use it for decisions you should not take alone. Pass `identifier` (e.g. "LAM-275"). '
    .'Several decisions? Send them as `questions` (one item each, with `options` if you see them): the '
    .'human answers them one by one in "Para decidir" and the answers come back together.'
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
            'question' => 'required_without:questions|nullable|string|max:10000',
            'questions' => 'required_without:question|nullable|array|max:30',
            'questions.*.text' => 'required|string|max:5000',
            'questions.*.options' => 'nullable|array|max:6',
            'questions.*.options.*' => 'string|max:300',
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

        $items = $data['questions'] ?? [['text' => (string) $data['question']]];
        $asked = Questions::ask($issue, $user, $items);
        $notified = $asked['notified'];

        $identifier = $issue->identifier();

        return Response::json([
            'identifier' => $identifier,
            'waiting' => true,
            'notified' => $notified,
            'questions' => count($asked['questions']),
            'summary' => (count($asked['questions']) === 1 ? 'Pregunta enviada' : count($asked['questions']).' preguntas enviadas')." en {$identifier}".($notified !== [] ? ' a '.implode(', ', $notified) : '')
                .'. Te devolveré esta tarea con issues-next cuando respondan; mientras, pide otra.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Issue id, e.g. "LAM-275".')->required(),
            'question' => $schema->string()->description('One question, in Spanish, self-contained: what you need decided and the options you see.'),
            'questions' => $schema->array()->items($schema->object([
                'text' => $schema->string()->required(),
                'options' => $schema->array()->items($schema->string()),
            ]))->description('Several questions at once, each self-contained, in Spanish. Use instead of `question`.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
