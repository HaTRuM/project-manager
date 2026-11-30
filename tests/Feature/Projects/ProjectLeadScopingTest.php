<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Projects\Models\Project;

beforeEach(function () {
    $this->outsider = User::factory()->create();

    $fix = makeWorkspaceFixture();
    $this->user = $fix['user'];
    $this->workspace = $fix['workspace'];
});

it('rejects a lead who is not a workspace member on store', function () {
    $this->actingAs($this->user)
        ->withSession(['current_workspace_id' => $this->workspace->id])
        ->from(route('projects.index'))
        ->post(route('projects.store'), [
            'name' => 'Leaky',
            'lead_user_id' => $this->outsider->id,
        ])
        ->assertSessionHasErrors('lead_user_id');

    expect(Project::withoutGlobalScopes()->where('name', 'Leaky')->exists())->toBeFalse();
});

it('accepts a workspace member as lead on store', function () {
    $this->actingAs($this->user)
        ->withSession(['current_workspace_id' => $this->workspace->id])
        ->post(route('projects.store'), [
            'name' => 'Led',
            'lead_user_id' => $this->user->id,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(Project::query()->where('name', 'Led')->value('lead_user_id'))->toBe($this->user->id);
});

it('rejects a lead who is not a workspace member on update', function () {
    $project = Project::factory()->create(['workspace_id' => $this->workspace->id]);

    $this->actingAs($this->user)
        ->withSession(['current_workspace_id' => $this->workspace->id])
        ->from(route('projects.index'))
        ->patch(route('projects.update', ['slug' => $project->slug]), [
            'lead_user_id' => $this->outsider->id,
        ])
        ->assertSessionHasErrors('lead_user_id');

    expect($project->fresh()->lead_user_id)->toBeNull();
});
