<?php

declare(strict_types=1);
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->f = makeClientFixture();
    $this->actingAs($this->f['user'])->withSession(['current_workspace_id' => $this->f['workspace']->id]);
});

it('puts a task under an épica', function () {
    $this->patch('/issues/'.$this->f['loose']->identifier(), ['parent_issue_id' => $this->f['epic']->id])
        ->assertSessionHasNoErrors();

    expect($this->f['loose']->fresh()->parent_issue_id)->toBe($this->f['epic']->id);
});

it('takes a task out of its épica', function () {
    $this->patch('/issues/'.$this->f['child']->identifier(), ['parent_issue_id' => null])
        ->assertSessionHasNoErrors();

    expect($this->f['child']->fresh()->parent_issue_id)->toBeNull();
});

it('refuses itself and cycles as parent', function () {
    $this->patch('/issues/'.$this->f['epic']->identifier(), ['parent_issue_id' => $this->f['epic']->id])
        ->assertSessionHasErrors('parent_issue_id');
    // epic -> child is already parent -> child; making child the epic's parent is a cycle.
    $this->patch('/issues/'.$this->f['epic']->identifier(), ['parent_issue_id' => $this->f['child']->id])
        ->assertSessionHasErrors('parent_issue_id');
});

it('refuses a parent from another workspace', function () {
    $other = makeWorkspaceFixture(['team' => ['key' => 'OTH']]);
    $foreign = makeIssue($other['team'], $other['workspace'], $other['states']['Todo']);
    app()->instance('current.workspace', $this->f['workspace']);

    $this->patch('/issues/'.$this->f['loose']->identifier(), ['parent_issue_id' => $foreign->id])
        ->assertSessionHasErrors('parent_issue_id');
});

it('offers open tasks of the team as épica candidates, never itself or its children', function () {
    $this->get('/issues/'.$this->f['epic']->identifier())
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('parent_candidates', fn ($c) => collect($c)->pluck('id')->doesntContain($this->f['epic']->id)
                && collect($c)->pluck('id')->doesntContain($this->f['child']->id)
                && collect($c)->pluck('id')->contains($this->f['loose']->id))
            // Regression: children were eager-loaded without their foreign
            // key, so the issue page never listed its sub-tasks.
            ->has('issue.children', 1)
        );
});
