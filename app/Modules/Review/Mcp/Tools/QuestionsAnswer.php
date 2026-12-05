<?php

declare(strict_types=1);

namespace App\Modules\Review\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Review\Models\IssueQuestion;
use App\Modules\Review\Support\Questions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Answer one question from questions-list (by `id`). People only: agents ask, humans answer. When the '
    .'last open question of an issue is answered, all answers go back to the issue as one comment and the '
    .'agent that asked gets the issue back.'
)]
class QuestionsAnswer extends Tool
{
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (auth()->user()?->isAgent()) {
            return Response::error('Las preguntas las responde una persona. Si sabes algo útil, déjalo como comentario.');
        }
        if (($refusal = $this->roleRefusal($workspace)) !== null) {
            return Response::error($refusal);
        }
        $answer = trim((string) $request->get('answer'));
        if ($answer === '') {
            return Response::error('Falta la respuesta.');
        }

        $q = IssueQuestion::query()->with('issue.team:id,key')->find((int) $request->get('id'));
        if ($q === null || $q->issue === null || $q->issue->workspace_id !== $workspace->id) {
            return Response::error('No encuentro esa pregunta en este espacio de trabajo.');
        }
        $last = Questions::answer($q, auth()->user(), mb_substr($answer, 0, 10000));
        $left = IssueQuestion::query()->where('issue_id', $q->issue_id)->whereNull('answered_at')->count();

        return Response::json([
            'identifier' => $q->issue->identifier(),
            'open_left' => $left,
            'summary' => $last ? "Respondidas todas las preguntas de {$q->issue->identifier()}; las respuestas van a la tarea."
                : "Respondida. Quedan {$left} en {$q->issue->identifier()}.",
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Question id from questions-list.')->required(),
            'answer' => $schema->string()->description('The answer, as the human said it.')->required(),
            'workspace_slug' => $schema->string(),
        ];
    }
}
