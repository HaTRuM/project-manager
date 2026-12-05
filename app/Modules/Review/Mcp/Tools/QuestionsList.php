<?php

declare(strict_types=1);

namespace App\Modules\Review\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Mcp\Tools\ResolvesIssueRefs;
use App\Modules\Review\Models\IssueQuestion;
use App\Modules\Review\Support\Questions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Questions waiting for a human answer, grouped by issue (agents ask them with issues-ask). Pass '
    .'`identifier` for one issue (answered ones included), or nothing for every open question in the '
    .'workspace. Answer with questions-answer. Spanish `summary` to read aloud.'
)]
class QuestionsList extends Tool
{
    use ResolvesIssueRefs;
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

        if ($request->get('identifier')) {
            [$issue, $error] = $this->resolveIssueRef($workspace, $request->get('identifier'), null);
            if ($issue === null) {
                return Response::error((string) $error);
            }
            $qs = Questions::of($issue);
            $open = count(array_filter($qs, fn ($q) => $q['answered_at'] === null));

            return Response::json([
                'identifier' => $issue->identifier(),
                'questions' => $qs,
                'summary' => $qs === [] ? "{$issue->identifier()} no tiene preguntas." : "{$issue->identifier()}: {$open} de ".count($qs).' preguntas sin responder.',
            ]);
        }

        $open = IssueQuestion::query()->whereNull('answered_at')
            ->whereHas('issue', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->with(['issue.team:id,key', 'askedBy:id,name,is_agent'])->orderBy('issue_id')->orderBy('position')->limit(200)->get();
        $groups = $open->groupBy('issue_id')->map(fn ($qs) => [
            'identifier' => $qs->first()->issue->identifier(),
            'title' => $qs->first()->issue->title,
            'questions' => $qs->map(fn (IssueQuestion $q) => Questions::present($q))->values()->all(),
        ])->values();

        return Response::json([
            'issues' => $groups->all(),
            'summary' => $open->isEmpty() ? 'No hay preguntas pendientes.'
                : $open->count().' preguntas pendientes en '.$groups->count().' tareas: '.$groups->take(5)->pluck('identifier')->implode(', ').'.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Issue id, e.g. "LAM-4". Omit for every open question.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
