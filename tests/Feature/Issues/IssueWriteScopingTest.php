<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Models\Label;
use App\Modules\Teams\Models\Team;
use App\Modules\Workspaces\Models\WorkspaceMember;

/*
 * Every ID the web issue form sends must belong to the issue's own
 * workspace (and team, for team-scoped records). A bare `exists:` rule
 * would let a member of workspace A attach rows from workspace B.
 */

beforeEach(function () {
    $other = makeWorkspaceFixture(['team' => ['key' => 'OPS', 'name' => 'Ops']]);
    $this->otherWorkspace = $other['workspace'];
    $this->otherUser = $other['user'];
    $this->otherTeam = $other['team'];
    $this->otherStates = $other['states'];

    $fix = makeWorkspaceFixture();
    $this->user = $fix['user'];
    $this->workspace = $fix['workspace'];
    $this->team = $fix['team'];
    $this->states = $fix['states'];

    $this->foreignProject = Project::factory()->create(['workspace_id' => $this->otherWorkspace->id]);
    $this->foreignCycle = Cycle::factory()->create(['team_id' => $this->otherTeam->id]);
    $this->foreignLabel = Label::factory()->create(['team_id' => $this->otherTeam->id]);

    $this->post = fn (array $payload) => $this->actingAs($this->user)
        ->withSession(['current_workspace_id' => $this->workspace->id])
        ->from(route('issues.index'))
        ->post(route('issues.store'), array_merge(['team_key' => 'ENG', 'title' => 'scoped'], $payload));

    $this->patchIssue = fn (Issue $issue, array $payload) => $this->actingAs($this->user)
        ->withSession(['current_workspace_id' => $this->workspace->id])
        ->from(route('issues.index'))
        ->patch(route('issues.update', ['identifier' => 'ENG-'.$issue->number]), $payload);
});

describe('store', function () {
    it('rejects a project from another workspace', function () {
        ($this->post)(['project_id' => $this->foreignProject->id])
            ->assertSessionHasErrors('project_id');

        expect(Issue::withoutGlobalScopes()->where('title', 'scoped')->exists())->toBeFalse();
    });

    it('rejects a cycle from another workspace', function () {
        ($this->post)(['cycle_id' => $this->foreignCycle->id])
            ->assertSessionHasErrors('cycle_id');
    });

    it('rejects a cycle of another team in the same workspace', function () {
        $sibling = Team::factory()->create(['workspace_id' => $this->workspace->id, 'key' => 'DES']);
        $cycle = Cycle::factory()->create(['team_id' => $sibling->id]);

        ($this->post)(['cycle_id' => $cycle->id])->assertSessionHasErrors('cycle_id');
    });

    it('rejects an assignee who is not a workspace member', function () {
        ($this->post)(['assignee_user_id' => $this->otherUser->id])
            ->assertSessionHasErrors('assignee_user_id');
    });

    it('rejects a workflow state of another team', function () {
        ($this->post)(['state_id' => $this->otherStates['Todo']->id])
            ->assertSessionHasErrors('state_id');
    });

    it('accepts ids that belong to the workspace and team', function () {
        $member = User::factory()->create();
        WorkspaceMember::create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $member->id,
            'role' => 'member',
            'joined_at' => now(),
        ]);
        $project = Project::factory()->create(['workspace_id' => $this->workspace->id]);
        $cycle = Cycle::factory()->create(['team_id' => $this->team->id]);

        ($this->post)([
            'project_id' => $project->id,
            'cycle_id' => $cycle->id,
            'assignee_user_id' => $member->id,
            'state_id' => $this->states['Todo']->id,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $issue = Issue::withoutGlobalScopes()->where('title', 'scoped')->firstOrFail();
        expect($issue->project_id)->toBe($project->id)
            ->and($issue->cycle_id)->toBe($cycle->id)
            ->and($issue->assignee_user_id)->toBe($member->id)
            ->and($issue->workflow_state_id)->toBe($this->states['Todo']->id);
    });
});

describe('update', function () {
    beforeEach(function () {
        $this->issue = makeIssue($this->team, $this->workspace, $this->states['Backlog']);
    });

    it('rejects a project from another workspace', function () {
        ($this->patchIssue)($this->issue, ['project_id' => $this->foreignProject->id])
            ->assertSessionHasErrors('project_id');

        expect($this->issue->fresh()->project_id)->toBeNull();
    });

    it('rejects a cycle from another workspace', function () {
        ($this->patchIssue)($this->issue, ['cycle_id' => $this->foreignCycle->id])
            ->assertSessionHasErrors('cycle_id');

        expect($this->issue->fresh()->cycle_id)->toBeNull();
    });

    it('rejects a label from another workspace', function () {
        ($this->patchIssue)($this->issue, ['labels' => [$this->foreignLabel->id]])
            ->assertSessionHasErrors('labels.0');

        expect($this->issue->fresh()->labels()->count())->toBe(0);
    });

    it('rejects a label of another team in the same workspace', function () {
        $sibling = Team::factory()->create(['workspace_id' => $this->workspace->id, 'key' => 'DES']);
        $label = Label::factory()->create(['team_id' => $sibling->id]);

        ($this->patchIssue)($this->issue, ['labels' => [$label->id]])
            ->assertSessionHasErrors('labels.0');
    });

    it('rejects an assignee who is not a workspace member', function () {
        ($this->patchIssue)($this->issue, ['assignee_user_id' => $this->otherUser->id])
            ->assertSessionHasErrors('assignee_user_id');

        expect($this->issue->fresh()->assignee_user_id)->toBeNull();
    });

    it('rejects a workflow state of another team', function () {
        ($this->patchIssue)($this->issue, ['workflow_state_id' => $this->otherStates['Done']->id])
            ->assertStatus(422);

        expect($this->issue->fresh()->workflow_state_id)->toBe($this->states['Backlog']->id);
    });

    it('still accepts same-team labels and clearing fields', function () {
        $label = Label::factory()->create(['team_id' => $this->team->id]);

        ($this->patchIssue)($this->issue, [
            'labels' => [$label->id],
            'assignee_user_id' => $this->user->id,
            'project_id' => null,
            'cycle_id' => null,
        ])->assertSessionHasNoErrors();

        $fresh = $this->issue->fresh();
        expect($fresh->labels()->pluck('labels.id')->all())->toBe([$label->id])
            ->and($fresh->assignee_user_id)->toBe($this->user->id);
    });
});
