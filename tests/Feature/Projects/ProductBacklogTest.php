<?php

declare(strict_types=1);

use App\Modules\Projects\Models\Project;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->f = makeClientFixture();
    $this->actingAs($this->f['user'])->withSession(['current_workspace_id' => $this->f['workspace']->id]);
});

it('shows the product backlog of a project grouped by épica', function () {
    $this->get('/projects/web-de-reservas/backlog')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('projects/Backlog')
            ->where('project.slug', 'web-de-reservas')
            ->has('epics', 1)
            ->where('epics.0.identifier', $this->f['epic']->identifier())
            ->has('epics.0.children', 1)
            ->has('tasks', 1)
            ->where('tasks.0.identifier', $this->f['loose']->identifier())
        );
});

it('reorders the backlog', function () {
    $ids = [$this->f['loose']->id, $this->f['epic']->id, $this->f['child']->id];

    $this->put('/projects/web-de-reservas/backlog/order', ['issue_ids' => $ids])->assertRedirect();

    expect($this->f['loose']->fresh()->sort_order)->toBeLessThan($this->f['epic']->fresh()->sort_order)
        ->and($this->f['epic']->fresh()->sort_order)->toBeLessThan($this->f['child']->fresh()->sort_order);
});

it('ignores tasks of other projects when reordering', function () {
    $before = $this->f['internal']->fresh()->sort_order;

    $this->put('/projects/web-de-reservas/backlog/order', ['issue_ids' => [$this->f['internal']->id, $this->f['loose']->id]])
        ->assertRedirect();

    expect($this->f['internal']->fresh()->sort_order)->toBe($before);
});

it('404s for a project of another workspace', function () {
    $other = makeWorkspaceFixture();
    Project::query()->create(['workspace_id' => $other['workspace']->id, 'name' => 'Ajeno', 'slug' => 'ajeno', 'state' => 'started']);
    app()->instance('current.workspace', $this->f['workspace']);

    $this->get('/projects/ajeno/backlog')->assertNotFound();
});
