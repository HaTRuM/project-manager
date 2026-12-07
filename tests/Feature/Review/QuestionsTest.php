<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Agents\Mcp\Tools\IssuesAsk;
use App\Modules\Agents\Mcp\Tools\IssuesNext;
use App\Modules\Agents\Support\AgentProvisioner;
use App\Modules\Issues\Models\Comment;
use App\Modules\Review\Mcp\Tools\QuestionsAnswer;
use App\Modules\Review\Mcp\Tools\QuestionsList;
use App\Modules\Review\Models\IssueQuestion;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

function qTool($user, string $tool, array $args = []): array
{
    return mcpToolJson(AimsServer::actingAs($user)->tool($tool, $args)->assertOk()->assertHasNoErrors());
}

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    $this->ws = $this->f['workspace'];
    $this->owner = $this->f['user'];
    $this->agent = app(AgentProvisioner::class)->create($this->ws, $this->owner, 'Analista', null)['agent'];
    $this->issue = makeIssue($this->f['team'], $this->ws, $this->f['states']['Todo'], [
        'title' => 'Cierre teórico de caja', 'assignee_user_id' => $this->agent->id, 'creator_user_id' => $this->owner->id,
    ]);
});

it('lets an agent ask several questions that a human answers one by one', function () {
    $res = qTool($this->agent, IssuesAsk::class, [
        'identifier' => $this->issue->identifier(),
        'questions' => [
            ['text' => '¿El importe teórico sale del TPV o se teclea?', 'options' => ['TPV', 'Tecleado']],
            ['text' => '¿Quién puede cerrar?'],
        ],
    ]);
    expect($res['questions'])->toBe(2)
        ->and($res['summary'])->toContain('2 preguntas')
        ->and($this->issue->fresh()->waiting_reply_since)->not->toBeNull();

    // On the issue page and in Para decidir, each one on its own.
    $this->actingAs($this->owner)->get("/issues/{$this->issue->identifier()}")->assertOk()
        ->assertInertia(fn ($p) => $p->has('review.questions', 2)->where('review.questions.0.options', ['TPV', 'Tecleado']));
    $this->actingAs($this->owner)->get('/decide')->assertOk()
        ->assertInertia(fn ($p) => $p->has('questions.0.items', 2));

    [$q1, $q2] = IssueQuestion::query()->orderBy('position')->get()->all();

    $this->actingAs($this->owner)->post("/questions/{$q1->id}/answer", ['answer' => 'TPV'])->assertRedirect();
    // One answered: still waiting, no answers comment yet.
    expect($this->issue->fresh()->waiting_reply_since)->not->toBeNull()
        ->and(Comment::query()->where('body', 'like', 'Respuestas:%')->exists())->toBeFalse();

    $this->actingAs($this->owner)->post("/questions/{$q2->id}/answer", ['answer' => 'Solo Admin'])->assertRedirect();
    $comment = Comment::query()->where('body', 'like', 'Respuestas:%')->first();
    expect($comment->body)->toContain('→ TPV')->toContain('→ Solo Admin')
        ->and($this->issue->fresh()->waiting_reply_since)->toBeNull();

    // The agent gets the issue back with the answers.
    $next = qTool($this->agent, IssuesNext::class);
    expect(array_column($next['questions'], 'answer'))->toBe(['TPV', 'Solo Admin']);
});

it('keeps the single question form working', function () {
    qTool($this->agent, IssuesAsk::class, ['identifier' => $this->issue->identifier(), 'question' => '¿Vale?']);

    expect(IssueQuestion::query()->count())->toBe(1)
        ->and($this->issue->fresh()->waiting_reply_since)->not->toBeNull();
});

it('answers by voice through MCP, but never from an agent', function () {
    qTool($this->agent, IssuesAsk::class, ['identifier' => $this->issue->identifier(), 'questions' => [['text' => 'A'], ['text' => 'B']]]);

    $list = qTool($this->owner, QuestionsList::class);
    expect($list['summary'])->toContain('2 preguntas pendientes');
    $id = $list['issues'][0]['questions'][0]['id'];

    AimsServer::actingAs($this->agent)->tool(QuestionsAnswer::class, ['id' => $id, 'answer' => 'yo mismo'])->assertHasErrors();
    $res = qTool($this->owner, QuestionsAnswer::class, ['id' => $id, 'answer' => 'Sí']);
    expect($res['open_left'])->toBe(1);
});

it('sends a changed answer back again', function () {
    qTool($this->agent, IssuesAsk::class, ['identifier' => $this->issue->identifier(), 'question' => '¿Color?']);
    $q = IssueQuestion::query()->first();
    $this->actingAs($this->owner)->post("/questions/{$q->id}/answer", ['answer' => 'Rojo']);
    $this->actingAs($this->owner)->post("/questions/{$q->id}/answer", ['answer' => 'Azul']);

    expect(Comment::query()->where('body', 'like', 'Respuestas:%')->pluck('body')->last())->toContain('→ Azul');
});

it('does not let another workspace answer', function () {
    qTool($this->agent, IssuesAsk::class, ['identifier' => $this->issue->identifier(), 'question' => '¿X?']);
    $other = makeWorkspaceFixture();
    $q = IssueQuestion::query()->first();

    $this->actingAs($other['user'])->post("/questions/{$q->id}/answer", ['answer' => 'hack'])->assertNotFound();
    expect($q->fresh()->answer)->toBeNull();
});
