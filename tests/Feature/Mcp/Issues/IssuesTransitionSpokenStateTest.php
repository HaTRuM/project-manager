<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Issues\Mcp\Tools\IssuesTransition;

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    $this->issue = makeIssue($this->f['team'], $this->f['workspace'], $this->f['states']['Todo'], ['title' => 'Exportar PDF']);
});

it('understands spoken Spanish state names', function (string $spoken, string $state) {
    AimsServer::actingAs($this->f['user'])
        ->tool(IssuesTransition::class, ['identifier' => $this->issue->identifier(), 'to' => $spoken])
        ->assertOk();

    expect($this->issue->fresh()->workflow_state_id)->toBe($this->f['states'][$state]->id);
})->with([
    ['hecha', 'Done'],
    ['Terminado', 'Done'],
    ['en curso', 'In Progress'],
    ['cancelada', 'Canceled'],
    ['pendiente', 'Todo'],
]);

it('still lists the states when the word means nothing', function () {
    AimsServer::actingAs($this->f['user'])
        ->tool(IssuesTransition::class, ['identifier' => $this->issue->identifier(), 'to' => 'volando'])
        ->assertHasErrors(["State 'volando' not found. Available: Triage, Backlog, Todo, In Progress, Done, Canceled"]);
});
