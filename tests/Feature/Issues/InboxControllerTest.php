<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Issues\Models\Comment;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $fix = makeWorkspaceFixture();
    $this->user = $fix['user'];
    $this->workspace = $fix['workspace'];
    $this->team = $fix['team'];
    $this->states = $fix['states'];
});

describe('InboxController::index', function () {
    it('redirects guests to login', function () {
        $response = $this->get(route('inbox.index'));

        $response->assertRedirect(route('login'));
    });

    it('renders the inbox page for authenticated users', function () {
        $response = $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->get(route('inbox.index'));

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page->component('inbox/Index'));
    });

    it('shows when someone else assigns me an issue, unread, saying so', function () {
        $other = addMember(['workspace' => $this->workspace], 'member');
        $issue = makeIssue($this->team, $this->workspace, $this->states['Backlog'], [
            'title' => 'do me', 'creator_user_id' => $other->id,
        ]);
        $this->actingAs($other)->patch('/issues/'.$issue->identifier(), ['assignee_user_id' => $this->user->id]);

        $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->get(route('inbox.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('feed', 1)
                ->where('feed.0.actor.name', $other->name)
                ->where('feed.0.summary', 'te la asignó')
                ->where('feed.0.unread', true)
                ->where('counts.unread', 1)
            );
    });

    it('never shows my own changes, and has no entry for an issue nobody touched', function () {
        $issue = makeIssue($this->team, $this->workspace, $this->states['Backlog'], [
            'creator_user_id' => $this->user->id, 'assignee_user_id' => $this->user->id,
        ]);
        $this->actingAs($this->user)->patch('/issues/'.$issue->identifier(), ['title' => 'renamed by me']);

        $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->get(route('inbox.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('feed', 0));
    });

    it('groups several changes on one issue, and reading it clears the dot', function () {
        $other = addMember(['workspace' => $this->workspace], 'member');
        $issue = makeIssue($this->team, $this->workspace, $this->states['Backlog'], ['creator_user_id' => $this->user->id]);
        $this->actingAs($other)->patch('/issues/'.$issue->identifier(), ['title' => 'uno']);
        $this->actingAs($other)->patch('/issues/'.$issue->identifier(), ['workflow_state_id' => $this->states['In Progress']->id]);

        $this->actingAs($this->user)->withSession(['current_workspace_id' => $this->workspace->id])
            ->get(route('inbox.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('feed', 1)
                ->where('feed.0.count', 2)
                ->where('feed.0.summary', 'la movió a In Progress'));

        $this->actingAs($this->user)->withSession(['current_workspace_id' => $this->workspace->id])
            ->get(route('inbox.index', ['preview' => $issue->identifier()]));

        $this->actingAs($this->user)->withSession(['current_workspace_id' => $this->workspace->id])
            ->get(route('inbox.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('feed.0.unread', false)->where('counts.unread', 0));
    });

    it('marks everything as read', function () {
        $other = addMember(['workspace' => $this->workspace], 'member');
        $issue = makeIssue($this->team, $this->workspace, $this->states['Backlog'], ['creator_user_id' => $this->user->id]);
        $this->actingAs($other)->patch('/issues/'.$issue->identifier(), ['title' => 'uno']);

        $this->actingAs($this->user)->withSession(['current_workspace_id' => $this->workspace->id])
            ->post(route('inbox.read'))->assertRedirect();

        $this->actingAs($this->user)->withSession(['current_workspace_id' => $this->workspace->id])
            ->get(route('inbox.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('feed', 1)->where('counts.unread', 0));
    });

    it('produces a "commented" entry with snippet for recent comments by another user', function () {
        $other = User::factory()->create();
        $issue = makeIssue($this->team, $this->workspace, $this->states['Backlog'], [
            'creator_user_id' => $this->user->id,
            'assignee_user_id' => $this->user->id,
        ]);

        Comment::factory()->create([
            'issue_id' => $issue->id,
            'user_id' => $other->id,
            'body' => 'hello there',
        ]);

        $response = $this->actingAs($this->user)
            ->withSession(['current_workspace_id' => $this->workspace->id])
            ->get(route('inbox.index'));

        $feed = $response->viewData('page')['props']['feed'] ?? null;
        expect($feed)->toBeArray();
        $kinds = collect($feed)->pluck('kind')->all();
        expect($kinds)->toContain('commented');
        $commented = collect($feed)->firstWhere('kind', 'commented');
        expect($commented['snippet'] ?? null)->toBe('hello there');
    });
});
