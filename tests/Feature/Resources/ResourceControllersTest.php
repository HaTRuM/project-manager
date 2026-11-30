<?php

declare(strict_types=1);

use App\Modules\Cycles\Models\Cycle;
use App\Modules\Cycles\Models\CycleResource;
use App\Modules\Issues\Models\IssueResource;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\ProjectResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * Issue / project / cycle resources (links + uploaded files). The parent is
 * always resolved inside the current workspace, so another workspace's
 * resources cannot be listed, added to or deleted.
 */

beforeEach(function () {
    // Workspace B uses the same team key on purpose: identifiers like ENG-1
    // and cycle numbers collide across workspaces.
    $b = makeWorkspaceFixture();
    $this->wsB = $b['workspace'];
    $this->issueB = makeIssue($b['team'], $b['workspace'], $b['states']['Backlog']);
    $this->projectB = Project::factory()->create(['workspace_id' => $this->wsB->id]);
    $this->cycleB = Cycle::factory()->create(['team_id' => $b['team']->id, 'number' => 1]);

    $a = makeWorkspaceFixture();
    $this->user = $a['user'];
    $this->workspace = $a['workspace'];
    $this->team = $a['team'];
    $this->issue = makeIssue($a['team'], $a['workspace'], $a['states']['Backlog']);
    $this->project = Project::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->cycle = Cycle::factory()->create(['team_id' => $this->team->id, 'number' => 1]);

    $this->as = fn () => $this->actingAs($this->user)
        ->withSession(['current_workspace_id' => $this->workspace->id]);

    $this->link = ['type' => 'link', 'name' => 'Spec', 'url' => 'https://example.com/spec'];
});

describe('issue resources', function () {
    it('adds and removes a link on an issue of the workspace', function () {
        ($this->as)()->post(route('issues.resources.store', ['identifier' => 'ENG-1']), $this->link)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $resource = IssueResource::query()->where('issue_id', $this->issue->id)->firstOrFail();
        expect($resource->url)->toBe('https://example.com/spec');
        expect(IssueResource::query()->where('issue_id', $this->issueB->id)->exists())->toBeFalse();

        ($this->as)()->delete(route('issues.resources.destroy', ['identifier' => 'ENG-1', 'id' => $resource->id]))
            ->assertRedirect();

        expect(IssueResource::query()->find($resource->id))->toBeNull();
    });

    it('stores an uploaded file', function () {
        Storage::fake('public');

        ($this->as)()->post(route('issues.resources.store', ['identifier' => 'ENG-1']), [
            'type' => 'file',
            'file' => UploadedFile::fake()->create('notes.pdf', 12, 'application/pdf'),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $resource = IssueResource::query()->where('issue_id', $this->issue->id)->firstOrFail();
        expect($resource->type)->toBe('file')
            ->and($resource->name)->toBe('notes.pdf')
            ->and($resource->getMedia('attachment'))->toHaveCount(1);
    });

    it('rejects an unknown resource type', function () {
        ($this->as)()->post(route('issues.resources.store', ['identifier' => 'ENG-1']), ['type' => 'ftp'])
            ->assertStatus(422);
    });

    it('cannot delete a resource of another workspace issue through its own identifier', function () {
        $foreign = IssueResource::create([
            'issue_id' => $this->issueB->id, 'type' => 'link', 'name' => 'x', 'url' => 'https://b.example',
        ]);

        ($this->as)()->delete(route('issues.resources.destroy', ['identifier' => 'ENG-1', 'id' => $foreign->id]))
            ->assertNotFound();

        expect(IssueResource::query()->find($foreign->id))->not->toBeNull();
    });
});

describe('project resources', function () {
    it('adds and removes a link on a project of the workspace', function () {
        ($this->as)()->post(route('projects.resources.store', ['slug' => $this->project->slug]), $this->link)
            ->assertRedirect();

        $resource = ProjectResource::query()->where('project_id', $this->project->id)->firstOrFail();

        ($this->as)()->delete(route('projects.resources.destroy', ['slug' => $this->project->slug, 'id' => $resource->id]))
            ->assertRedirect();

        expect(ProjectResource::query()->find($resource->id))->toBeNull();
    });

    it('returns 404 for a project of another workspace', function () {
        $foreign = ProjectResource::create([
            'project_id' => $this->projectB->id, 'type' => 'link', 'name' => 'x', 'url' => 'https://b.example',
        ]);

        ($this->as)()->post(route('projects.resources.store', ['slug' => $this->projectB->slug]), $this->link)
            ->assertNotFound();
        ($this->as)()->delete(route('projects.resources.destroy', ['slug' => $this->projectB->slug, 'id' => $foreign->id]))
            ->assertNotFound();
        ($this->as)()->delete(route('projects.resources.destroy', ['slug' => $this->project->slug, 'id' => $foreign->id]))
            ->assertNotFound();

        expect(ProjectResource::query()->where('project_id', $this->projectB->id)->count())->toBe(1);
    });
});

describe('cycle resources', function () {
    it('adds and removes a link on a cycle of the workspace team', function () {
        ($this->as)()->post(route('cycles.resources.store', ['number' => 1, 'team' => 'ENG']), $this->link)
            ->assertRedirect();

        $resource = CycleResource::query()->where('cycle_id', $this->cycle->id)->firstOrFail();
        expect(CycleResource::query()->where('cycle_id', $this->cycleB->id)->exists())->toBeFalse();

        ($this->as)()->delete(route('cycles.resources.destroy', ['number' => 1, 'id' => $resource->id, 'team' => 'ENG']))
            ->assertRedirect();

        expect(CycleResource::query()->find($resource->id))->toBeNull();
    });

    it('cannot delete a resource of another workspace cycle', function () {
        $foreign = CycleResource::create([
            'cycle_id' => $this->cycleB->id, 'type' => 'link', 'name' => 'x', 'url' => 'https://b.example',
        ]);

        ($this->as)()->delete(route('cycles.resources.destroy', ['number' => 1, 'id' => $foreign->id, 'team' => 'ENG']))
            ->assertNotFound();

        expect(CycleResource::query()->find($foreign->id))->not->toBeNull();
    });
});
