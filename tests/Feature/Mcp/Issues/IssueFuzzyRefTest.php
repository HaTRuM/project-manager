<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Issues\Mcp\Tools\IssuesComment;
use App\Modules\Issues\Mcp\Tools\IssuesGet;
use App\Modules\Issues\Mcp\Tools\IssuesStart;
use App\Modules\Issues\Mcp\Tools\IssuesTransition;
use App\Modules\Issues\Mcp\Tools\IssuesUpdate;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

beforeEach(function () {
    $this->f = makeClientFixture();
    $this->migracion = makeIssue($this->f['team'], $this->f['workspace'], $this->f['states']['Todo'], ['title' => 'Migración de citas antiguas']);
});

it('finds an issue by every word of a title fragment', function () {
    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])
        ->tool(IssuesGet::class, ['query' => 'formulario cita'])->assertOk());

    expect($body['identifier'])->toBe($this->f['child']->identifier());
});

it('ignores accents and case', function () {
    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])
        ->tool(IssuesGet::class, ['query' => 'MIGRACION'])->assertOk());

    expect($body['identifier'])->toBe($this->migracion->identifier());
});

it('treats an identifier that is not TEAMKEY-N as title words', function () {
    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])
        ->tool(IssuesGet::class, ['identifier' => 'exportar pdf'])->assertOk());

    expect($body['identifier'])->toBe($this->f['loose']->identifier());
});

it('asks to disambiguate when several open issues match', function () {
    AimsServer::actingAs($this->f['user'])
        ->tool(IssuesGet::class, ['query' => 'cita'])
        ->assertHasErrors([
            'Varias tareas coinciden con «cita»',
            $this->f['child']->identifier().' «Formulario de cita»',
            $this->migracion->identifier().' «Migración de citas antiguas»',
        ]);
});

it('prefers the only open issue over finished ones', function () {
    $this->migracion->update(['workflow_state_id' => $this->f['states']['Done']->id]);

    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])
        ->tool(IssuesGet::class, ['query' => 'cita'])->assertOk());

    expect($body['identifier'])->toBe($this->f['child']->identifier());
});

it('never guesses the open one on a write', function () {
    $this->migracion->update(['workflow_state_id' => $this->f['states']['Done']->id]);

    AimsServer::actingAs($this->f['user'])
        ->tool(IssuesTransition::class, ['query' => 'cita', 'to' => 'Todo'])
        ->assertHasErrors(['Varias tareas coinciden con «cita»', $this->migracion->identifier()]);

    expect($this->migracion->fresh()->workflow_state_id)->toBe($this->f['states']['Done']->id);
});

it('understands identifiers mangled by speech', function (string $spoken) {
    $number = $this->f['loose']->number;

    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])
        ->tool(IssuesGet::class, ['identifier' => sprintf($spoken, $number)])->assertOk());

    expect($body['identifier'])->toBe($this->f['loose']->identifier());
})->with(['eng %d', 'ENG%d', 'ENG - %d']);

it('keeps words like "fase 2" as a title when no team has that key', function () {
    $fase = makeIssue($this->f['team'], $this->f['workspace'], $this->f['states']['Todo'], ['title' => 'Fase 2 del portal']);

    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])
        ->tool(IssuesGet::class, ['query' => 'fase 2'])->assertOk());

    expect($body['identifier'])->toBe($fase->identifier());
});

it('says so when nothing matches', function () {
    AimsServer::actingAs($this->f['user'])
        ->tool(IssuesGet::class, ['query' => 'facturación electrónica'])
        ->assertHasErrors(['Ninguna tarea coincide con «facturación electrónica»']);
});

it('requires an identifier or a query', function () {
    AimsServer::actingAs($this->f['user'])
        ->tool(IssuesGet::class, [])
        ->assertHasErrors(['identificador']);
});

it('skips archived issues and other workspaces', function () {
    $this->migracion->update(['archived_at' => now()]);
    $other = makeWorkspaceFixture(['team' => ['key' => 'OTR']]);
    makeIssue($other['team'], $other['workspace'], $other['states']['Todo'], ['title' => 'Migración secreta']);

    AimsServer::actingAs($this->f['user'])
        ->tool(IssuesGet::class, ['query' => 'migracion'])
        ->assertHasErrors(['Ninguna tarea coincide con «migracion»']);
});

it('works on the other issue tools', function () {
    $user = $this->f['user'];

    AimsServer::actingAs($user)->tool(IssuesComment::class, ['query' => 'exportar pdf', 'body' => 'Hola'])->assertOk();
    expect($this->f['loose']->comments()->count())->toBe(1);

    AimsServer::actingAs($user)->tool(IssuesTransition::class, ['query' => 'exportar pdf', 'to' => 'Done'])->assertOk();
    expect($this->f['loose']->fresh()->workflow_state_id)->toBe($this->f['states']['Done']->id);

    AimsServer::actingAs($user)->tool(IssuesStart::class, ['query' => 'migracion'])->assertOk();
    expect($this->migracion->fresh()->workflow_state_id)->toBe($this->f['states']['In Progress']->id);

    AimsServer::actingAs($user)->tool(IssuesUpdate::class, ['query' => 'refactor interno', 'priority' => 1, 'skip_plan' => true])->assertOk();
    expect($this->f['internal']->fresh()->priority->value)->toBe(1);
});

it('issues-start never picks among several title matches, even if only one is open', function () {
    makeIssue($this->f['team'], $this->f['workspace'], $this->f['states']['Done'], ['title' => 'Migración de citas antiguas (fase 0)']);

    AimsServer::actingAs($this->f['user'])
        ->tool(IssuesStart::class, ['query' => 'migracion citas'])
        ->assertHasErrors(['Varias tareas coinciden']);

    expect($this->migracion->fresh()->workflow_state_id)->not->toBe($this->f['states']['In Progress']->id);
});
