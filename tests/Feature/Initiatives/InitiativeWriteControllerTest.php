<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Initiatives\Models\Initiative;
use App\Modules\Projects\Models\Project;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $other = makeWorkspaceFixture(['team' => ['key' => 'OPS']]);
    $this->otherWorkspace = $other['workspace'];
    $this->otherUser = $other['user'];

    $fix = makeWorkspaceFixture();
    $this->user = $fix['user'];
    $this->workspace = $fix['workspace'];

    $this->as = fn (User $user, $workspace) => $this->actingAs($user)
        ->withSession(['current_workspace_id' => $workspace->id]);

    $this->makeInitiative = fn ($workspace, array $attrs = []) => Initiative::withoutGlobalScopes()->create(array_merge([
        'workspace_id' => $workspace->id,
        'name' => 'Growth',
        'slug' => 'growth-'.uniqid(),
        'state' => 'planned',
        'color' => '#6366f1',
    ], $attrs));
});

describe('store', function () {
    it('creates an initiative in the current workspace', function () {
        ($this->as)($this->user, $this->workspace)
            ->post(route('initiatives.store'), [
                'name' => 'Q3 Growth',
                'owner_user_id' => $this->user->id,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $initiative = Initiative::withoutGlobalScopes()->where('name', 'Q3 Growth')->firstOrFail();
        expect($initiative->workspace_id)->toBe($this->workspace->id)
            ->and($initiative->slug)->toStartWith('q3-growth-')
            ->and($initiative->owner_user_id)->toBe($this->user->id)
            ->and($initiative->completed_at)->toBeNull();
    });

    it('stamps completed_at when created already completed', function () {
        ($this->as)($this->user, $this->workspace)
            ->post(route('initiatives.store'), ['name' => 'Done one', 'state' => 'completed'])
            ->assertRedirect();

        expect(Initiative::withoutGlobalScopes()->where('name', 'Done one')->value('completed_at'))->not->toBeNull();
    });

    it('rejects an owner who is not a workspace member', function () {
        ($this->as)($this->user, $this->workspace)
            ->from(route('initiatives.index'))
            ->post(route('initiatives.store'), [
                'name' => 'Leaky',
                'owner_user_id' => $this->otherUser->id,
            ])
            ->assertSessionHasErrors('owner_user_id');

        expect(Initiative::withoutGlobalScopes()->where('name', 'Leaky')->exists())->toBeFalse();
    });

    it('drops a parent initiative from another workspace', function () {
        $foreign = ($this->makeInitiative)($this->otherWorkspace);

        ($this->as)($this->user, $this->workspace)
            ->post(route('initiatives.store'), [
                'name' => 'Child',
                'parent_initiative_id' => $foreign->id,
            ])
            ->assertRedirect();

        expect(Initiative::withoutGlobalScopes()->where('name', 'Child')->value('parent_initiative_id'))->toBeNull();
    });
});

describe('update', function () {
    it('updates fields and manages completed_at on state change', function () {
        $initiative = ($this->makeInitiative)($this->workspace);

        ($this->as)($this->user, $this->workspace)
            ->patch(route('initiatives.update', ['slug' => $initiative->slug]), [
                'name' => 'Renamed',
                'state' => 'completed',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $fresh = $initiative->fresh();
        expect($fresh->name)->toBe('Renamed')
            ->and($fresh->completed_at)->not->toBeNull();

        ($this->as)($this->user, $this->workspace)
            ->patch(route('initiatives.update', ['slug' => $initiative->slug]), ['state' => 'active']);

        expect($initiative->fresh()->completed_at)->toBeNull();
    });

    it('rejects an owner who is not a workspace member', function () {
        $initiative = ($this->makeInitiative)($this->workspace);

        ($this->as)($this->user, $this->workspace)
            ->from(route('initiatives.index'))
            ->patch(route('initiatives.update', ['slug' => $initiative->slug]), [
                'owner_user_id' => $this->otherUser->id,
            ])
            ->assertSessionHasErrors('owner_user_id');

        expect($initiative->fresh()->owner_user_id)->toBeNull();
    });

    it('refuses to make an initiative its own parent', function () {
        $initiative = ($this->makeInitiative)($this->workspace);

        ($this->as)($this->user, $this->workspace)
            ->patch(route('initiatives.update', ['slug' => $initiative->slug]), [
                'parent_initiative_id' => $initiative->id,
            ]);

        expect($initiative->fresh()->parent_initiative_id)->toBeNull();
    });
});

describe('projects', function () {
    it('attaches and detaches a project of the same workspace', function () {
        $initiative = ($this->makeInitiative)($this->workspace);
        $project = Project::factory()->create(['workspace_id' => $this->workspace->id]);

        ($this->as)($this->user, $this->workspace)
            ->post(route('initiatives.projects.attach', ['slug' => $initiative->slug]), [
                'project_id' => $project->id,
            ])
            ->assertRedirect();

        expect($initiative->projects()->pluck('projects.id')->all())->toBe([$project->id]);

        ($this->as)($this->user, $this->workspace)
            ->delete(route('initiatives.projects.detach', ['slug' => $initiative->slug, 'project' => $project->id]))
            ->assertRedirect();

        expect($initiative->projects()->count())->toBe(0);
    });

    it('returns 404 when attaching a project of another workspace', function () {
        $initiative = ($this->makeInitiative)($this->workspace);
        $foreign = Project::factory()->create(['workspace_id' => $this->otherWorkspace->id]);

        ($this->as)($this->user, $this->workspace)
            ->post(route('initiatives.projects.attach', ['slug' => $initiative->slug]), [
                'project_id' => $foreign->id,
            ])
            ->assertNotFound();

        expect($initiative->projects()->count())->toBe(0);
    });
});

describe('workspace isolation', function () {
    beforeEach(function () {
        $this->foreign = ($this->makeInitiative)($this->otherWorkspace, ['name' => 'Secret']);
    });

    it('does not show another workspace initiative', function () {
        ($this->as)($this->user, $this->workspace)
            ->get(route('initiatives.show', ['slug' => $this->foreign->slug]))
            ->assertNotFound();
    });

    it('does not list another workspace initiatives', function () {
        ($this->makeInitiative)($this->workspace, ['name' => 'Mine']);

        ($this->as)($this->user, $this->workspace)
            ->get(route('initiatives.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('initiatives/Index')
                ->has('initiatives', 1)
                ->where('initiatives.0.name', 'Mine'));
    });

    it('cannot update, or attach projects to, another workspace initiative', function () {
        $project = Project::factory()->create(['workspace_id' => $this->workspace->id]);

        ($this->as)($this->user, $this->workspace)
            ->patch(route('initiatives.update', ['slug' => $this->foreign->slug]), ['name' => 'Pwned'])
            ->assertNotFound();

        ($this->as)($this->user, $this->workspace)
            ->post(route('initiatives.projects.attach', ['slug' => $this->foreign->slug]), [
                'project_id' => $project->id,
            ])
            ->assertNotFound();

        expect($this->foreign->fresh()->name)->toBe('Secret')
            ->and($this->foreign->projects()->count())->toBe(0);
    });

    it('forbids switching the session to a workspace the user is not a member of', function () {
        ($this->as)($this->user, $this->otherWorkspace)
            ->get(route('initiatives.show', ['slug' => $this->foreign->slug]))
            ->assertForbidden();
    });
});
