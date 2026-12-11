<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Issues\Mcp\Tools\IssuesArchive;
use App\Modules\Issues\Mcp\Tools\IssuesResources;
use App\Modules\Issues\Models\IssueActivity;
use App\Modules\Issues\Models\IssueResource;

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    $this->issue = makeIssue($this->f['team'], $this->f['workspace'], $this->f['states']['Todo'], ['title' => 'Pasarela de pago']);
    $this->id = $this->issue->identifier();
});

it('adds a link with the same activity entry as the web, then removes it', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesResources::class, [
        'action' => 'add', 'identifier' => $this->id, 'name' => 'Figma', 'url' => 'https://figma.test/x',
    ])->assertOk()->assertHasNoErrors()->assertSee("Enlace «Figma» añadido a {$this->id}");

    $added = IssueActivity::query()->where('issue_id', $this->issue->id)->where('kind', 'resource_added')->firstOrFail();
    expect($added->payload)->toMatchArray(['resource_type' => 'link', 'resource_name' => 'Figma', 'resource_url' => 'https://figma.test/x']);

    AimsServer::actingAs($this->f['user'])->tool(IssuesResources::class, [
        'action' => 'remove', 'identifier' => $this->id, 'resource' => 'https://figma.test/x',
    ])->assertOk()->assertHasNoErrors();

    expect(IssueResource::query()->count())->toBe(0)
        ->and(IssueActivity::query()->where('kind', 'resource_removed')->exists())->toBeTrue();
});

it('refuses non-http links', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesResources::class, [
        'action' => 'add', 'identifier' => $this->id, 'name' => 'X', 'url' => 'file:///etc/passwd',
    ])->assertHasErrors(['http o https']);

    expect(IssueResource::query()->count())->toBe(0);
});

it('never removes from an issue found only by title', function () {
    IssueResource::create(['issue_id' => $this->issue->id, 'type' => 'link', 'name' => 'Doc', 'url' => 'https://a.test']);

    AimsServer::actingAs($this->f['user'])->tool(IssuesResources::class, [
        'action' => 'remove', 'query' => 'pasarela', 'resource' => 'Doc',
    ])->assertHasErrors(["identifier: \"{$this->id}\""]);

    expect(IssueResource::query()->count())->toBe(1);
});

it('lists candidates when the link is unknown', function () {
    IssueResource::create(['issue_id' => $this->issue->id, 'type' => 'link', 'name' => 'Doc', 'url' => 'https://a.test']);

    AimsServer::actingAs($this->f['user'])->tool(IssuesResources::class, [
        'action' => 'remove', 'identifier' => $this->id, 'resource' => 'Otro',
    ])->assertHasErrors(['no tiene ningún recurso «Otro»', 'Doc']);
});

it('never reaches an issue of another workspace', function () {
    $mine = $this->f;
    $other = makeWorkspaceFixture();
    $foreign = makeIssue($other['team'], $other['workspace'], $other['states']['Todo']);
    IssueResource::create(['issue_id' => $foreign->id, 'type' => 'link', 'name' => 'Ajeno', 'url' => 'https://b.test']);

    AimsServer::actingAs($mine['user'])->tool(IssuesResources::class, [
        'action' => 'remove', 'identifier' => $foreign->identifier(), 'resource' => 'Ajeno', 'workspace_slug' => $mine['workspace']->slug,
    ])->assertHasErrors();

    expect(IssueResource::query()->where('issue_id', $foreign->id)->count())->toBe(1);
});

it('records archive and unarchive activity like the web', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesArchive::class, ['identifier' => $this->id])->assertOk();
    AimsServer::actingAs($this->f['user'])->tool(IssuesArchive::class, ['identifier' => $this->id])
        ->assertHasErrors(['ya está archivada']);
    AimsServer::actingAs($this->f['user'])->tool(IssuesArchive::class, ['identifier' => $this->id, 'unarchive' => true])->assertOk();

    expect(IssueActivity::query()->where('issue_id', $this->issue->id)->orderBy('id')->pluck('kind')->all())
        ->toBe(['archived', 'unarchived']);
});

it('keeps try and design links, updating a repeated url', function () {
    $add = fn (array $a) => AimsServer::actingAs($this->f['user'])->tool(IssuesResources::class, ['action' => 'add', 'identifier' => $this->id] + $a);
    $add(['name' => 'Preview', 'url' => 'https://pr-1.test', 'kind' => 'probar'])->assertHasNoErrors();
    $add(['name' => 'Preview, 2ª vuelta', 'url' => 'https://pr-1.test'])->assertHasNoErrors();
    $add(['name' => 'Maqueta', 'url' => 'https://figma.test/y', 'kind' => 'diseno'])->assertHasNoErrors();
    $add(['name' => 'X', 'url' => 'https://x.test', 'kind' => 'otra'])->assertHasErrors();

    expect(IssueResource::query()->orderBy('id')->get()->map->only(['name', 'kind'])->all())->toBe([
        ['name' => 'Preview, 2ª vuelta', 'kind' => 'probar'], ['name' => 'Maqueta', 'kind' => 'diseno'],
    ])->and(IssueActivity::query()->where('kind', 'resource_added')->count())->toBe(2);
});
