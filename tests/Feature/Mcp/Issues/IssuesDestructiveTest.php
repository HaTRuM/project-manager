<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Issues\Mcp\Tools\IssuesArchive;
use App\Modules\Issues\Mcp\Tools\IssuesDelete;
use App\Modules\Issues\Models\Issue;

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    $this->issue = makeIssue($this->f['team'], $this->f['workspace'], $this->f['states']['Todo'], ['title' => 'Exportar PDF']);
    $this->id = $this->issue->identifier();
});

it('only previews a delete without confirm', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesDelete::class, ['identifier' => $this->id])
        ->assertHasErrors(["{$this->id} «Exportar PDF»", 'confirm: true']);

    expect(Issue::query()->find($this->issue->id))->not->toBeNull();
});

it('never deletes an issue found by title words, even confirmed', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesDelete::class, ['query' => 'exportar', 'confirm' => true])
        ->assertHasErrors(["identifier: \"{$this->id}\""]);

    expect(Issue::query()->find($this->issue->id))->not->toBeNull();
});

it('moves the issue to the trash with the identifier and confirm', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesDelete::class, ['identifier' => $this->id, 'confirm' => true])
        ->assertOk()
        ->assertSee('papelera');

    expect(Issue::query()->find($this->issue->id))->toBeNull()
        ->and(Issue::withTrashed()->find($this->issue->id))->not->toBeNull();
});

it('deletes with a spoken identifier and confirm', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesDelete::class, ['identifier' => 'eng '.$this->issue->number, 'confirm' => true])
        ->assertOk();

    expect(Issue::query()->find($this->issue->id))->toBeNull();
});

it('unarchives by identifier', function () {
    $this->issue->forceFill(['archived_at' => now()])->save();

    AimsServer::actingAs($this->f['user'])->tool(IssuesArchive::class, ['identifier' => $this->id, 'unarchive' => true])
        ->assertOk()
        ->assertSee('vuelve a estar activa');

    expect($this->issue->fresh()->archived_at)->toBeNull();
});

it('does not delete with confirm false', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesDelete::class, ['identifier' => $this->id, 'confirm' => false])
        ->assertHasErrors(['confirm: true']);

    expect(Issue::query()->find($this->issue->id))->not->toBeNull();
});

it('archives by title and says how to undo it', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesArchive::class, ['query' => 'exportar pdf'])
        ->assertOk()
        ->assertSee('unarchive');

    expect($this->issue->fresh()->archived_at)->not->toBeNull();
});

it('does not let a guest delete an issue over MCP, like the web', function () {
    $guest = addMember($this->f, 'guest');

    AimsServer::actingAs($guest)->tool(IssuesDelete::class, ['identifier' => $this->id, 'confirm' => true])
        ->assertHasErrors(['Los invitados no pueden hacer esto']);

    expect(Issue::query()->find($this->issue->id))->not->toBeNull();
});
