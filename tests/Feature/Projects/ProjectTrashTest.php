<?php

declare(strict_types=1);

use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\ProjectMilestone;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $b = makeWorkspaceFixture(['team' => ['key' => 'OPS']]);
    $this->wsB = $b['workspace'];
    $this->projectB = Project::factory()->create(['workspace_id' => $this->wsB->id, 'name' => 'Foreign']);

    $a = makeWorkspaceFixture();
    $this->user = $a['user'];
    $this->workspace = $a['workspace'];
    $this->project = Project::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Mine']);
    $this->issue = makeIssue($a['team'], $a['workspace'], $a['states']['Backlog'], [
        'project_id' => $this->project->id,
    ]);

    $this->as = fn () => $this->actingAs($this->user)
        ->withSession(['current_workspace_id' => $this->workspace->id]);

    $this->trashed = fn (Project $p) => Project::withoutGlobalScopes()->withTrashed()->find($p->id);
});

it('moves a project and its issues to the trash, then restores both', function () {
    ($this->as)()->delete(route('projects.destroy', ['slug' => $this->project->slug]))
        ->assertRedirect(route('projects.index'));

    expect(($this->trashed)($this->project)->deleted_at)->not->toBeNull()
        ->and(Issue::withoutGlobalScopes()->withTrashed()->find($this->issue->id)->deleted_at)->not->toBeNull();

    ($this->as)()->get(route('trash.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('trash/Index')
            ->has('projects', 1)
            ->where('projects.0.slug', $this->project->slug)
            ->where('projects.0.issues_count', 1));

    ($this->as)()->post(route('projects.restore', ['slug' => $this->project->slug]))
        ->assertRedirect(route('projects.show', ['slug' => $this->project->slug]));

    expect(($this->trashed)($this->project)->deleted_at)->toBeNull()
        ->and(Issue::withoutGlobalScopes()->find($this->issue->id)->deleted_at)->toBeNull();
});

it('permanently deletes a trashed project', function () {
    ($this->as)()->delete(route('projects.destroy', ['slug' => $this->project->slug]));

    ($this->as)()->delete(route('projects.force-destroy', ['slug' => $this->project->slug]))
        ->assertRedirect(route('trash.index'));

    expect(($this->trashed)($this->project))->toBeNull();
});

it('refuses to permanently delete a project that is not in the trash', function () {
    ($this->as)()->delete(route('projects.force-destroy', ['slug' => $this->project->slug]))
        ->assertNotFound();

    expect(Project::withoutGlobalScopes()->find($this->project->id))->not->toBeNull();
});

it('only lists the current workspace trash', function () {
    $this->projectB->delete();

    ($this->as)()->get(route('trash.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('projects', 0));
});

it('cannot trash, restore or force-delete another workspace project', function () {
    ($this->as)()->delete(route('projects.destroy', ['slug' => $this->projectB->slug]))->assertNotFound();
    expect(($this->trashed)($this->projectB)->deleted_at)->toBeNull();

    $this->projectB->delete();

    ($this->as)()->post(route('projects.restore', ['slug' => $this->projectB->slug]))->assertNotFound();
    ($this->as)()->delete(route('projects.force-destroy', ['slug' => $this->projectB->slug]))->assertNotFound();

    $fresh = ($this->trashed)($this->projectB);
    expect($fresh)->not->toBeNull()
        ->and($fresh->deleted_at)->not->toBeNull();
});

it('soft-deletes an issue of the workspace and 404s on another workspace issue', function () {
    $b = makeWorkspaceFixture(['team' => ['key' => 'QA']]);
    $foreign = makeIssue($b['team'], $b['workspace'], $b['states']['Backlog']);

    ($this->as)()->delete(route('issues.destroy', ['identifier' => 'QA-'.$foreign->number]))->assertNotFound();
    expect(Issue::withoutGlobalScopes()->find($foreign->id)->deleted_at)->toBeNull();

    ($this->as)()->delete(route('issues.destroy', ['identifier' => 'ENG-'.$this->issue->number]))
        ->assertRedirect(route('issues.index', ['team' => 'ENG']));
    // withoutGlobalScopes() also drops the SoftDeletes scope, so inspect deleted_at.
    expect(Issue::withoutGlobalScopes()->find($this->issue->id)->deleted_at)->not->toBeNull();
});

it('restores the milestones trashed together with the project', function () {
    $milestone = ProjectMilestone::query()->create(['project_id' => $this->project->id, 'name' => 'MVP', 'sort_order' => 1]);

    ($this->as)()->delete(route('projects.destroy', ['slug' => $this->project->slug]));
    expect(ProjectMilestone::withTrashed()->find($milestone->id)->deleted_at)->not->toBeNull();

    ($this->as)()->post(route('projects.restore', ['slug' => $this->project->slug]));
    expect(ProjectMilestone::withTrashed()->find($milestone->id)->deleted_at)->toBeNull();
});
