<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Agents\Support\AgentProvisioner;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Review\Mcp\Tools\IdeasDecide;
use App\Modules\Review\Mcp\Tools\IdeasList;
use App\Modules\Review\Mcp\Tools\IdeasPropose;
use App\Modules\Review\Support\Ideas;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

function ideaTool($user, string $tool, array $args = []): array
{
    return mcpToolJson(AimsServer::actingAs($user)->tool($tool, $args)->assertOk()->assertHasNoErrors());
}

function propose($agent, string $title, string $kind = 'tarea'): Issue
{
    $res = ideaTool($agent, IdeasPropose::class, [
        'project_slug' => 'web', 'title' => $title, 'kind' => $kind,
        'why' => 'Los clientes preguntan por esto cada semana en el soporte.',
    ]);

    return Issue::query()->where('number', (int) explode('-', $res['identifier'])[1])->firstOrFail();
}

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    $this->ws = $this->f['workspace'];
    $this->owner = $this->f['user'];
    $this->agent = app(AgentProvisioner::class)->create($this->ws, $this->owner, 'Analista', null)['agent'];
    $this->project = Project::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Web', 'slug' => 'web', 'state' => 'started', 'creator_user_id' => $this->owner->id]);
});

it('lets an agent propose an idea that waits in Para decidir, out of every queue', function () {
    $idea = propose($this->agent, 'Exportar facturas a CSV', 'historia');

    expect($idea->workflowState->type)->toBe('triage')
        ->and($idea->assignee_user_id)->toBeNull()
        ->and($idea->project_id)->toBe($this->project->id)
        ->and($idea->labels->pluck('name')->all())->toBe([Ideas::LABEL]);

    $this->actingAs($this->owner)->get('/decide')->assertOk()
        ->assertInertia(fn ($p) => $p->has('ideas', 1)
            ->where('ideas.0.title', 'Exportar facturas a CSV')
            ->where('ideas.0.suggested', 'historia')
            ->where('ideas.0.proposed_by_agent', true));
});

it('sends a user story to the backlog and a task to Pendiente', function () {
    $story = propose($this->agent, 'Exportar facturas');
    $task = propose($this->agent, 'Arreglar el pie de página');

    $this->actingAs($this->owner)->post("/ideas/{$story->identifier()}/decide", ['decision' => 'historia'])->assertRedirect();
    $this->actingAs($this->owner)->post("/ideas/{$task->identifier()}/decide", ['decision' => 'tarea'])->assertRedirect();

    $story->refresh()->load('labels', 'workflowState');
    expect($story->workflowState->type)->toBe('backlog')
        ->and($story->labels->pluck('name')->sort()->values()->all())->toBe(['Historia', 'Idea'])
        ->and($task->fresh()->workflowState->type)->toBe('unstarted');

    $this->actingAs($this->owner)->get('/decide')->assertInertia(fn ($p) => $p->has('ideas', 0));
});

it('remembers discarded ideas with the reason and refuses to propose them again', function () {
    $idea = propose($this->agent, 'Modo oscuro para el portal');
    $this->actingAs($this->owner)->post("/ideas/{$idea->identifier()}/decide", ['decision' => 'descartar', 'reason' => 'Los clientes no lo usan'])->assertRedirect();

    expect($idea->fresh()->workflowState->type)->toBe('canceled');

    $list = ideaTool($this->agent, IdeasList::class, ['status' => 'descartada']);
    expect($list['ideas'][0]['title'])->toBe('Modo oscuro para el portal')
        ->and($list['ideas'][0]['discard_reason'])->toBe('Los clientes no lo usan');

    AimsServer::actingAs($this->agent)->tool(IdeasPropose::class, [
        'project_slug' => 'web', 'title' => 'Modo  oscuro para el portal!',
        'why' => 'Otra vez la misma idea, con otras palabras.',
    ])->assertSee('Ya hay una idea igual');
});

it('caps pending ideas per project and keeps the decision for people', function () {
    foreach (range(1, Ideas::MAX_PENDING) as $n) {
        propose($this->agent, "Idea número {$n}");
    }
    AimsServer::actingAs($this->agent)->tool(IdeasPropose::class, [
        'project_slug' => 'web', 'title' => 'Una más', 'why' => 'Porque sí, y lo explico con calma.',
    ])->assertSee('esperando decisión');

    $first = Issue::query()->orderBy('id')->first();
    AimsServer::actingAs($this->agent)->tool(IdeasDecide::class, [
        'identifier' => $first->identifier(), 'decision' => 'tarea',
    ])->assertSee('las decide una persona');

    ideaTool($this->owner, IdeasDecide::class, ['identifier' => $first->identifier(), 'decision' => 'tarea']);
    expect($first->fresh()->workflowState->type)->toBe('unstarted');
});

it('only decides on pending ideas', function () {
    $plain = makeIssue($this->f['team'], $this->ws, $this->f['states']['Triage'], ['creator_user_id' => $this->owner->id]);
    $this->actingAs($this->owner)->post("/ideas/{$plain->identifier()}/decide", ['decision' => 'tarea'])->assertNotFound();
});

it('hides ideas from the client until they are accepted', function () {
    $f = makeClientFixture();
    $new = fn (string $title) => Ideas::propose($f['workspace'], $f['project'], $f['team'], $f['user'], $title, 'Porque lo piden en soporte.', 'tarea');
    [$pending, $discarded, $accepted] = [$new('Idea pendiente'), $new('Idea descartada'), $new('Idea aceptada')];
    Ideas::discard($discarded, $f['user'], 'No');
    Ideas::accept($accepted, $f['user'], 'tarea');

    $this->actingAs($f['contact']);
    $this->get("/portal/proyectos/{$f['project']->slug}")->assertOk()
        ->assertDontSee('Idea pendiente')->assertDontSee('Idea descartada')->assertSee('Idea aceptada');
    $this->get("/portal/tareas/{$pending->identifier()}")->assertNotFound();
    $this->get("/portal/tareas/{$discarded->identifier()}")->assertNotFound();
    $this->get("/portal/tareas/{$accepted->identifier()}")->assertOk();
});
