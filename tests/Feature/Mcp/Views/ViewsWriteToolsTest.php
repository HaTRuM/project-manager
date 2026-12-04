<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Models\Label;
use App\Modules\Views\Mcp\Tools\ViewsDelete;
use App\Modules\Views\Mcp\Tools\ViewsSave;
use App\Modules\Views\Models\IssueView;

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
    $this->ana = addMember($this->f, 'member');
    $this->bug = Label::create(['team_id' => $this->f['team']->id, 'name' => 'Bug']);
    $this->project = Project::factory()->create(['workspace_id' => $this->f['workspace']->id, 'name' => 'Pagos']);
});

it('creates a team view from names, stored in the shape the web opens', function () {
    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])->tool(ViewsSave::class, [
        'name' => 'Bugs urgentes', 'scope' => 'team', 'team_key' => 'eng', 'grouping' => 'assignee',
        'filters' => ['assignee' => $this->ana->email, 'state' => 'Started', 'priority' => 'urgent', 'project' => 'pagos', 'labels' => ['bug']],
    ])->assertOk()->assertHasNoErrors());

    expect($body['summary'])->toBe('Vista creada: «Bugs urgentes» (team ENG).')
        ->and($body['view']['filters'])->toMatchArray(['assignee' => $this->ana->email, 'project' => 'Pagos', 'labels' => ['Bug']]);

    $view = IssueView::query()->findOrFail($body['view']['id']);
    expect($view->filters)->toBe([
        'assignee' => (string) $this->ana->id, 'state' => 'started', 'priority' => 1,
        'project' => $this->project->id, 'labels' => [$this->bug->id],
    ]);

    $this->actingAs($this->f['user'])->withSession(['current_workspace_id' => $this->f['workspace']->id])
        ->get(route('views.show', ['view' => $view->id]))
        ->assertRedirect('/issues?'.http_build_query([
            'team' => 'ENG', 'assignee' => (string) $this->ana->id, 'state' => 'started', 'priority' => '1',
            'project' => (string) $this->project->id, 'labels' => (string) $this->bug->id, 'group' => 'assignee',
        ]));
});

it('refuses unknown filter values and writes nothing', function () {
    AimsServer::actingAs($this->f['user'])->tool(ViewsSave::class, ['name' => 'X', 'filters' => ['labels' => ['Nada']]])
        ->assertHasErrors(['no existe la etiqueta «Nada»', 'Bug (ENG)']);
    AimsServer::actingAs($this->f['user'])->tool(ViewsSave::class, ['name' => 'X', 'filters' => ['state' => 'hecho']])
        ->assertHasErrors(['Filtro state']);
    AimsServer::actingAs($this->f['user'])->tool(ViewsSave::class, ['name' => 'X', 'scope' => 'team'])
        ->assertHasErrors(['necesita team_key']);
    AimsServer::actingAs($this->f['user'])->tool(ViewsSave::class, ['name' => 'X', 'sorting' => 'random'])
        ->assertHasErrors(['sorting debe ser']);

    expect(IssueView::query()->count())->toBe(0);
});

it('edits its own view by name and replaces filters', function () {
    mcpToolJson(AimsServer::actingAs($this->f['user'])->tool(ViewsSave::class, [
        'name' => 'Mías', 'filters' => ['assignee' => 'me', 'state' => 'started'],
    ])->assertOk());

    AimsServer::actingAs($this->f['user'])->tool(ViewsSave::class, [
        'view' => 'mías', 'name' => 'Mías abiertas', 'scope' => 'workspace', 'filters' => ['assignee' => 'me'],
    ])->assertOk()->assertHasNoErrors()->assertSee('Vista actualizada');

    $view = IssueView::query()->sole();
    expect($view->name)->toBe('Mías abiertas')
        ->and($view->scope->value)->toBe('workspace')
        ->and($view->filters)->toBe(['assignee' => 'me']);
});

it('never edits or deletes a view of someone else', function () {
    $theirs = IssueView::create([
        'workspace_id' => $this->f['workspace']->id, 'name' => 'De Ana', 'owner_user_id' => $this->ana->id,
        'scope' => 'workspace', 'filters' => [], 'grouping' => 'status', 'sorting' => 'priority',
    ]);

    AimsServer::actingAs($this->f['user'])->tool(ViewsSave::class, ['view' => 'De Ana', 'name' => 'Mía'])
        ->assertHasErrors(['Solo su autor']);
    AimsServer::actingAs($this->f['user'])->tool(ViewsDelete::class, ['view' => (string) $theirs->id, 'confirm' => true])
        ->assertHasErrors(['Solo su autor']);

    expect($theirs->fresh()->name)->toBe('De Ana');
});

it('refuses a duplicate name among its own views', function () {
    AimsServer::actingAs($this->f['user'])->tool(ViewsSave::class, ['name' => 'Bugs'])->assertOk();
    AimsServer::actingAs($this->f['user'])->tool(ViewsSave::class, ['name' => 'bugs'])
        ->assertHasErrors(['Ya tienes una vista «Bugs»']);

    expect(IssueView::query()->count())->toBe(1);
});

it('previews a delete, then deletes on confirm', function () {
    AimsServer::actingAs($this->f['user'])->tool(ViewsSave::class, ['name' => 'Temporal'])->assertOk();

    AimsServer::actingAs($this->f['user'])->tool(ViewsDelete::class, ['view' => 'temporal'])
        ->assertHasErrors(['No se ha borrado nada', '«Temporal»', 'confirm: true']);
    expect(IssueView::query()->count())->toBe(1);

    AimsServer::actingAs($this->f['user'])->tool(ViewsDelete::class, ['view' => 'temporal', 'confirm' => true])
        ->assertOk()->assertHasNoErrors();
    expect(IssueView::query()->count())->toBe(0);
});

it('never reaches a view of another workspace', function () {
    $mine = $this->f;
    $other = makeWorkspaceFixture();
    $foreign = IssueView::withoutGlobalScopes()->create([
        'workspace_id' => $other['workspace']->id, 'name' => 'Ajena', 'owner_user_id' => $mine['user']->id,
        'scope' => 'personal', 'filters' => [], 'grouping' => 'status', 'sorting' => 'priority',
    ]);

    AimsServer::actingAs($mine['user'])->tool(ViewsDelete::class, [
        'view' => (string) $foreign->id, 'confirm' => true, 'workspace_slug' => $mine['workspace']->slug,
    ])->assertHasErrors(['No tienes ninguna vista']);

    expect(IssueView::withoutGlobalScopes()->find($foreign->id))->not->toBeNull();
});
