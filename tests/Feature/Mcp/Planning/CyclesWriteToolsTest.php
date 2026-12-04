<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Cycles\Mcp\Tools\CyclesClose;
use App\Modules\Cycles\Mcp\Tools\CyclesResources;
use App\Modules\Cycles\Mcp\Tools\CyclesUpdate;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Cycles\Models\CycleResource;
use App\Modules\Teams\Models\Team;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    $this->current = Cycle::query()->create([
        'team_id' => $this->f['team']->id, 'name' => 'Sprint 7', 'number' => 7,
        'starts_at' => now()->subDays(3), 'ends_at' => now()->addDays(4),
    ]);
});

it('updates the current sprint by default', function () {
    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])->tool(CyclesUpdate::class, [
        'name' => 'Sprint de pagos', 'description' => 'Cobrar con tarjeta',
    ])->assertOk()->assertHasNoErrors());

    expect($body['summary'])->toBe('ENG sprint 7 «Sprint de pagos» actualizado: nombre, objetivo.')
        ->and($body['cycle']['description'])->toBe('Cobrar con tarjeta')
        ->and($this->current->fresh()->name)->toBe('Sprint de pagos');
});

it('refuses an end date before the start and writes nothing', function () {
    AimsServer::actingAs($this->f['user'])->tool(CyclesUpdate::class, [
        'cycle' => '7', 'ends_at' => now()->subWeeks(2)->toDateString(),
    ])->assertHasErrors(['anterior a la de inicio']);

    expect($this->current->fresh()->ends_at->isFuture())->toBeTrue();
});

it('lists the sprints when the number does not exist', function () {
    AimsServer::actingAs($this->f['user'])->tool(CyclesUpdate::class, ['cycle' => '99', 'name' => 'X'])
        ->assertHasErrors(['No existe el sprint 99 en ENG', '7 (Sprint 7)']);
});

it('asks for the team when there are several and writes nothing', function () {
    Team::factory()->create(['workspace_id' => $this->f['workspace']->id, 'key' => 'OPS', 'name' => 'Ops']);

    AimsServer::actingAs($this->f['user'])->tool(CyclesUpdate::class, ['name' => 'X'])
        ->assertHasErrors(['team_key', 'ENG, OPS']);

    expect($this->current->fresh()->name)->toBe('Sprint 7');
});

it('never reaches a sprint of another workspace', function () {
    $mine = $this->f;
    $other = makeWorkspaceFixture();
    $foreign = Cycle::query()->create([
        'team_id' => $other['team']->id, 'name' => 'Ajeno', 'number' => 7,
        'starts_at' => now()->subDays(3), 'ends_at' => now()->addDays(4),
    ]);

    AimsServer::actingAs($mine['user'])->tool(CyclesUpdate::class, [
        'team_key' => 'ENG', 'cycle' => '7', 'name' => 'Mío', 'workspace_slug' => $mine['workspace']->slug,
    ])->assertOk();
    AimsServer::actingAs($mine['user'])->tool(CyclesUpdate::class, [
        'team_key' => 'ENG', 'cycle' => '7', 'name' => 'Mío', 'workspace_slug' => $other['workspace']->slug,
    ])->assertHasErrors(['not a member']);

    expect($foreign->fresh()->name)->toBe('Ajeno')
        ->and($this->current->fresh()->name)->toBe('Mío');
});

it('previews a close without touching anything, then closes carrying work to the next sprint', function () {
    $todo = makeIssue($this->f['team'], $this->f['workspace'], $this->f['states']['Todo'], ['cycle_id' => $this->current->id]);
    $done = makeIssue($this->f['team'], $this->f['workspace'], $this->f['states']['Done'], ['cycle_id' => $this->current->id]);

    AimsServer::actingAs($this->f['user'])->tool(CyclesClose::class, ['carry_to' => 'next'])
        ->assertHasErrors(['No se ha cerrado nada', '1 tarea(s) sin terminar pasarían a un sprint nuevo', 'confirm: true']);

    expect($this->current->fresh()->completed_at)->toBeNull()
        ->and(Cycle::query()->count())->toBe(1);

    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])->tool(CyclesClose::class, [
        'cycle' => '7', 'carry_to' => 'next', 'confirm' => true,
    ])->assertOk()->assertHasNoErrors());

    $next = Cycle::query()->where('number', 8)->firstOrFail();
    expect($body['moved'])->toBe(1)
        ->and($body['next']['number'])->toBe(8)
        ->and($body['summary'])->toContain('reopen: true')
        ->and($this->current->fresh()->completed_at)->not->toBeNull()
        ->and($todo->fresh()->cycle_id)->toBe($next->id)
        ->and($done->fresh()->cycle_id)->toBe($this->current->id);
});

it('requires carry_to and sends work back to the backlog when asked', function () {
    $todo = makeIssue($this->f['team'], $this->f['workspace'], $this->f['states']['Todo'], ['cycle_id' => $this->current->id]);

    AimsServer::actingAs($this->f['user'])->tool(CyclesClose::class, ['confirm' => true])
        ->assertHasErrors(['Falta carry_to']);
    expect($this->current->fresh()->completed_at)->toBeNull();

    AimsServer::actingAs($this->f['user'])->tool(CyclesClose::class, ['carry_to' => 'backlog', 'confirm' => true])
        ->assertOk()->assertHasNoErrors();

    expect($todo->fresh()->cycle_id)->toBeNull();

    AimsServer::actingAs($this->f['user'])->tool(CyclesClose::class, ['cycle' => '7', 'carry_to' => 'backlog', 'confirm' => true])
        ->assertHasErrors(['ya está cerrado']);
});

it('reopens a closed sprint', function () {
    $this->current->forceFill(['completed_at' => now()])->save();

    AimsServer::actingAs($this->f['user'])->tool(CyclesUpdate::class, ['cycle' => '7', 'reopen' => true])
        ->assertOk()->assertHasNoErrors();

    expect($this->current->fresh()->completed_at)->toBeNull();
});

it('lets a guest edit sprints, like the web', function () {
    $guest = addMember($this->f, 'guest');

    AimsServer::actingAs($guest)->tool(CyclesUpdate::class, ['cycle' => '7', 'name' => 'Por invitado'])
        ->assertOk()->assertHasNoErrors();
});

it('adds, lists and removes sprint links', function () {
    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])->tool(CyclesResources::class, [
        'action' => 'add', 'name' => 'Spec', 'url' => 'https://docs.test/spec',
    ])->assertOk()->assertHasNoErrors());

    expect($body['summary'])->toBe('Enlace «Spec» añadido a ENG sprint 7.')
        ->and($body['resources'][0])->toMatchArray(['type' => 'link', 'name' => 'Spec', 'url' => 'https://docs.test/spec']);

    AimsServer::actingAs($this->f['user'])->tool(CyclesResources::class, [
        'action' => 'add', 'name' => 'Malo', 'url' => 'javascript:alert(1)',
    ])->assertHasErrors(['http o https']);

    AimsServer::actingAs($this->f['user'])->tool(CyclesResources::class, ['action' => 'list'])
        ->assertOk()->assertSee('Spec');

    AimsServer::actingAs($this->f['user'])->tool(CyclesResources::class, ['action' => 'remove', 'resource' => 'spec'])
        ->assertOk()->assertHasNoErrors();

    expect(CycleResource::query()->count())->toBe(0);
});

it('never removes on an ambiguous name, nor a file', function () {
    foreach (['https://a.test', 'https://b.test'] as $url) {
        CycleResource::create(['cycle_id' => $this->current->id, 'type' => 'link', 'name' => 'Doc', 'url' => $url]);
    }
    CycleResource::create(['cycle_id' => $this->current->id, 'type' => 'file', 'name' => 'Acta.pdf', 'url' => null]);

    AimsServer::actingAs($this->f['user'])->tool(CyclesResources::class, ['action' => 'remove', 'resource' => 'Doc'])
        ->assertHasErrors(['Varios recursos coinciden', 'https://a.test', 'https://b.test']);
    AimsServer::actingAs($this->f['user'])->tool(CyclesResources::class, ['action' => 'remove', 'resource' => 'Acta.pdf'])
        ->assertHasErrors(['es un archivo']);

    expect(CycleResource::query()->count())->toBe(3);
});
