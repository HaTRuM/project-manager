<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Cycles\Mcp\Tools\CyclesGet;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Teams\Models\Team;

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    Cycle::query()->create(['team_id' => $this->f['team']->id, 'name' => 'Sprint 6', 'number' => 6, 'starts_at' => now()->subWeeks(3), 'ends_at' => now()->subWeek()]);
    Cycle::query()->create(['team_id' => $this->f['team']->id, 'name' => 'Sprint 7', 'number' => 7, 'starts_at' => now()->subDays(3), 'ends_at' => now()->addDays(4)]);
});

it('returns the current sprint when no number is given', function () {
    AimsServer::actingAs($this->f['user'])->tool(CyclesGet::class, ['team_key' => 'ENG'])
        ->assertOk()
        ->assertSee('Sprint 7');
});

it('needs no team key in a single-team workspace', function () {
    AimsServer::actingAs($this->f['user'])->tool(CyclesGet::class, [])
        ->assertOk()
        ->assertSee('Sprint 7');
});

it('asks for the team when there are several', function () {
    Team::factory()->create(['workspace_id' => $this->f['workspace']->id, 'key' => 'OPS', 'name' => 'Ops']);

    AimsServer::actingAs($this->f['user'])->tool(CyclesGet::class, [])
        ->assertHasErrors(['team_key', 'ENG', 'OPS']);
});

it('says when a team has no sprint running', function () {
    Cycle::query()->where('number', 7)->update(['completed_at' => now()]);

    AimsServer::actingAs($this->f['user'])->tool(CyclesGet::class, ['team_key' => 'ENG'])
        ->assertHasErrors(['ENG no tiene ningún sprint en curso']);
});
