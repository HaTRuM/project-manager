<?php

declare(strict_types=1);

use App\Modules\Cycles\Models\Cycle;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->f = makeOfferFixture();
    sendOffer($this->f['offer']);
    $this->actingAs($this->f['user'])->withSession(['current_workspace_id' => $this->f['workspace']->id]);
    $this->cycle = Cycle::query()->create(['team_id' => $this->f['team']->id, 'name' => 'Sprint 1', 'number' => 1, 'starts_at' => now(), 'ends_at' => now()->addWeeks(2)]);
});

function decide($pkg, string $status): void
{
    $pkg->update(['status' => $status, 'decided_at' => now()]);
}

it('orders accepted packages so dependencies come first, whatever the priority', function () {
    decide($this->f['pkgA'], 'accepted');
    decide($this->f['pkgB'], 'accepted');
    $this->f['pkgB']->update(['dev_priority' => 1]);
    $this->f['pkgA']->update(['dev_priority' => 2]);

    $this->get('/plan')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('offers/Plan')
            ->has('packages', 2)
            ->where('packages.0.title', 'Exportaciones')
            ->where('packages.0.status', 'ready')
            ->where('packages.1.title', 'Citas online')
            ->where('packages.1.status', 'blocked')
            ->where('packages.1.blocked_by.0.title', 'Exportaciones')
        );
});

it('blocks a package whose dependency the client has not accepted', function () {
    decide($this->f['pkgB'], 'accepted');

    $this->get('/plan')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('packages', 1)
        ->where('packages.0.status', 'blocked')
        ->where('packages.0.blocked_by.0.status', 'pending')
        ->where('summary.pending', 1)
    );
});

it('unblocks a package once its dependency is done', function () {
    decide($this->f['pkgA'], 'accepted');
    decide($this->f['pkgB'], 'accepted');
    $this->f['loose']->update(['workflow_state_id' => $this->f['states']['Done']->id]);

    $this->get('/plan')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('packages.0.status', 'done')
        // Its task was already started in the fixture: no longer blocked.
        ->where('packages.1.status', 'in_progress')
        ->where('packages.1.blocked_by', [])
    );
});

it('refuses to put a task of a blocked package into a sprint', function () {
    decide($this->f['pkgA'], 'accepted');
    decide($this->f['pkgB'], 'accepted');

    $this->patch('/issues/'.$this->f['child']->identifier(), ['cycle_id' => $this->cycle->id])
        ->assertSessionHasErrors('cycle_id');
    expect($this->f['child']->fresh()->cycle_id)->toBeNull();

    $this->patch('/issues/'.$this->f['loose']->identifier(), ['cycle_id' => $this->cycle->id])
        ->assertSessionHasNoErrors();
});

it('refuses to start a task of a blocked package', function () {
    decide($this->f['pkgA'], 'accepted');
    decide($this->f['pkgB'], 'accepted');
    $this->f['child']->update(['workflow_state_id' => $this->f['states']['Todo']->id]);

    $this->patch('/issues/'.$this->f['child']->identifier(), ['workflow_state_id' => $this->f['states']['In Progress']->id])
        ->assertSessionHasErrors('workflow_state_id');
    expect($this->f['child']->fresh()->workflow_state_id)->toBe($this->f['states']['Todo']->id);
});

it('does not block tasks that are in no package', function () {
    $this->patch('/issues/'.$this->f['internal']->identifier(), ['cycle_id' => $this->cycle->id])
        ->assertSessionHasNoErrors();
});
