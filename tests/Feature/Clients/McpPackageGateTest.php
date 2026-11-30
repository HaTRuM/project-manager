<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Issues\Mcp\Tools\IssuesStart;
use App\Modules\Issues\Mcp\Tools\IssuesTransition;
use App\Modules\Issues\Mcp\Tools\IssuesUpdate;

beforeEach(function () {
    $this->f = makeOfferFixture();
    sendOffer($this->f['offer']);
    $this->f['pkgB']->update(['status' => 'accepted', 'decided_at' => now()]);
    $this->f['child']->update(['workflow_state_id' => $this->f['states']['Todo']->id]);
    $this->id = $this->f['child']->identifier();
    $this->msg = 'Tarea bloqueada: su paquete depende de «Exportaciones», que el cliente aún no lo ha aceptado.';
});

it('issues-start refuses a task of a blocked package', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesStart::class, ['identifier' => $this->id])
        ->assertHasErrors([$this->msg]);

    expect($this->f['child']->fresh()->workflow_state_id)->toBe($this->f['states']['Todo']->id);
});

it('issues-transition refuses to start it', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesTransition::class, ['identifier' => $this->id, 'to' => 'In Progress'])
        ->assertHasErrors([$this->msg]);
});

it('issues-update refuses to put it in a sprint', function () {
    Cycle::query()->create(['team_id' => $this->f['team']->id, 'name' => 'Sprint 7', 'number' => 7, 'starts_at' => now(), 'ends_at' => now()->addWeeks(2)]);

    AimsServer::actingAs($this->f['user'])
        ->tool(IssuesUpdate::class, ['identifier' => $this->id, 'cycle_number' => 7, 'skip_plan' => true])
        ->assertHasErrors([$this->msg]);

    expect($this->f['child']->fresh()->cycle_id)->toBeNull();
});
