<?php

declare(strict_types=1);

namespace App\Modules\Agents\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Agents\Support\AgentQueue;
use App\Modules\Issues\Mcp\Tools\PresentsBoardIssues;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssueLinks;
use App\Modules\Projects\Models\Project;
use App\Modules\Review\Models\Delivery;
use App\Modules\Review\Support\Criteria;
use App\Modules\Review\Support\Questions;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Your next piece of work — call it when you are free. Order: (1) resume an issue you already started '
    .'that is not waiting for a human (it includes the latest answers to your questions); (2) otherwise '
    .'CLAIM the next issue assigned to you that is ready: highest priority first, skipping issues blocked '
    .'by open "blocks" relations or by offer packages. Claiming moves it to the team\'s started state '
    .'atomically, so two callers never get the same issue (one identity = one worker; run several agents '
    .'as several identities). Returns the issue, its description and plan, the workspace and project '
    .'instructions for agents, recent comments, the git branch and a Spanish `summary`. `mode` is '
    .'resume | claimed | empty. It includes the acceptance criteria and the feedback of a returned delivery. '
    .'When stuck, ask with issues-ask; when done, hand it in with issues-submit (not issues-transition).'
)]
class IssuesNext extends Tool
{
    use PresentsBoardIssues;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        $user = auth()->user();
        $queue = app(AgentQueue::class);

        $resume = $queue->working($workspace, (int) $user->getKey())->first();
        if ($resume !== null) {
            return Response::json($this->present($workspace, $resume, 'resume', []));
        }

        $claim = $queue->claimNext($workspace, $user, fn (Issue $i): string => $this->issueBranchName($i));
        if ($claim['issue'] === null) {
            $waiting = $queue->waiting($workspace, (int) $user->getKey());

            return Response::json([
                'mode' => 'empty',
                'summary' => 'No tienes trabajo listo.'
                    .($waiting->isNotEmpty() ? ' Esperas respuesta en '.$waiting->map->identifier()->implode(', ').'.' : '')
                    .($claim['skipped'] !== [] ? ' Pendientes pero no listas: '.implode('; ', $claim['skipped']).'.' : ''),
                'waiting_for_reply' => $waiting->map->identifier()->values()->all(),
                'not_ready' => $claim['skipped'],
            ]);
        }

        return Response::json($this->present($workspace, $claim['issue'], 'claimed', $claim['skipped']));
    }

    /** @param  list<string>  $skipped */
    private function present(Workspace $workspace, Issue $issue, string $mode, array $skipped): array
    {
        $issue->load(['team:id,key', 'workflowState', 'plan', 'parent']);
        $identifier = $issue->identifier();
        $project = $issue->project_id ? Project::query()->withoutGlobalScopes()->find($issue->project_id) : null;

        $comments = Comment::query()
            ->where('issue_id', $issue->id)
            ->with('user:id,name,is_agent')
            ->orderByDesc('created_at')
            ->limit(12)
            ->get()
            ->reverse()
            ->map(fn (Comment $c): array => [
                'author' => $c->user?->name,
                'author_is_agent' => (bool) $c->user?->is_agent,
                'question' => (bool) $c->is_question,
                'body' => mb_substr((string) $c->body, 0, 4000),
                'at' => $c->created_at?->toIso8601String(),
            ])->values()->all();

        $plan = $issue->plan;
        $branch = $this->issueBranchName($issue);

        return [
            'mode' => $mode,
            'summary' => ($mode === 'resume' ? "Sigue con {$identifier}" : "Te toca {$identifier}")
                ." «{$issue->title}». Rama {$branch}.",
            'issue' => [
                'identifier' => $identifier,
                'title' => $issue->title,
                'state' => $issue->workflowState?->name,
                'priority' => (int) ($issue->priority?->value ?? 0),
                'description' => $issue->description,
                'epic' => $issue->parent ? ['identifier' => $issue->parent->identifier(), 'title' => $issue->parent->title] : null,
                'project' => $project ? ['slug' => $project->slug, 'name' => $project->name] : null,
                'url' => url('/issues/'.$identifier),
            ],
            'acceptance_criteria' => Criteria::of($issue),
            // Where to try it, designs and documents left so far.
            'links' => IssueLinks::of($issue),
            'appetite' => $issue->appetite,
            // Questions asked on this issue and what the humans answered.
            'questions' => Questions::of($issue),
            'last_review' => ($last = Delivery::query()->where('issue_id', $issue->id)->where('status', Delivery::RETURNED)->latest('id')->first())
                ? ['returned_by' => $last->decider?->name, 'feedback' => $last->feedback, 'at' => $last->decided_at?->toIso8601String()]
                : null,
            'when_done' => 'Trabaja en la rama `branch` (así la PR se enlaza sola y se ve qué tocó; revísalo con issues-changes). Deja con issues-resources la URL donde probarlo (kind "probar") y los diseños (kind "diseno") en cuanto los tengas. Entrega con issues-submit (resumen, enlace de prueba y evidencia por criterio); no la marques como hecha tú.',
            'branch' => $branch,
            'plan' => $plan ? ['format' => $plan->format, 'version' => $plan->version, 'content' => mb_substr((string) $plan->content, 0, 20000)] : null,
            'instructions' => [
                'workspace' => $workspace->agent_instructions,
                'project' => $project?->agent_instructions,
            ],
            'comments' => $comments,
            'skipped' => $skipped,
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace_slug' => $schema->string(),
        ];
    }
}
