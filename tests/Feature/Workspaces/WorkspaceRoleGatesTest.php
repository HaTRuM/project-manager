<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Models\Label;
use App\Modules\Workspaces\Models\WorkspaceMember;

beforeEach(function () {
    $fix = makeWorkspaceFixture();
    $this->workspace = $fix['workspace'];
    $this->team = $fix['team'];
    $this->project = Project::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Web']);
    $this->issue = makeIssue($fix['team'], $fix['workspace'], $fix['states']['Backlog'], []);
    $this->label = Label::query()->create(['team_id' => $this->team->id, 'name' => 'bug', 'color' => '#ff0000']);

    $this->as = function (string $role) {
        $user = User::factory()->create();
        WorkspaceMember::query()->create([
            'workspace_id' => $this->workspace->id, 'user_id' => $user->id,
            'role' => $role, 'joined_at' => now(),
        ]);

        return $this->actingAs($user)->withSession(['current_workspace_id' => $this->workspace->id]);
    };
});

it('keeps admin-only actions away from members', function () {
    $this->project->forceFill(['deleted_at' => now()])->save();

    ($this->as)('member')->delete(route('projects.force-destroy', ['slug' => $this->project->slug]))->assertForbidden();
    ($this->as)('member')->patch(route('labels.update', ['id' => $this->label->id]), ['name' => 'x'])->assertForbidden();
    ($this->as)('member')->delete(route('labels.destroy', ['id' => $this->label->id]))->assertForbidden();
    ($this->as)('member')->patch(route('teams.update', ['key' => 'ENG']), ['github_repo_full_name' => 'evil/repo'])->assertForbidden();
    ($this->as)('member')->post(route('github-app.sync'))->assertForbidden();

    expect(Project::withoutGlobalScopes()->withTrashed()->find($this->project->id))->not->toBeNull()
        ->and($this->label->fresh()->name)->toBe('bug')
        ->and($this->team->fresh()->github_repo_full_name)->toBeNull();
});

it('lets an admin delete a trashed project for good and edit labels', function () {
    $this->project->forceFill(['deleted_at' => now()])->save();

    ($this->as)('admin')->delete(route('projects.force-destroy', ['slug' => $this->project->slug]))->assertRedirect();
    ($this->as)('admin')->patch(route('labels.update', ['id' => $this->label->id]), ['name' => 'bugfix'])->assertRedirect();

    expect(Project::withoutGlobalScopes()->withTrashed()->find($this->project->id))->toBeNull()
        ->and($this->label->fresh()->name)->toBe('bugfix');
});

it('lets members but not guests delete issues and trash projects', function () {
    ($this->as)('guest')->delete(route('issues.destroy', ['identifier' => 'ENG-'.$this->issue->number]))->assertForbidden();
    ($this->as)('guest')->delete(route('projects.destroy', ['slug' => $this->project->slug]))->assertForbidden();
    expect(Issue::query()->find($this->issue->id))->not->toBeNull();

    ($this->as)('member')->delete(route('issues.destroy', ['identifier' => 'ENG-'.$this->issue->number]))->assertRedirect();
    ($this->as)('member')->delete(route('projects.destroy', ['slug' => $this->project->slug]))->assertRedirect();

    ($this->as)('guest')->post(route('projects.restore', ['slug' => $this->project->slug]))->assertForbidden();
    ($this->as)('member')->post(route('projects.restore', ['slug' => $this->project->slug]))->assertRedirect();

    expect(Issue::query()->find($this->issue->id))->toBeNull()
        ->and(Project::query()->find($this->project->id))->not->toBeNull();
});
