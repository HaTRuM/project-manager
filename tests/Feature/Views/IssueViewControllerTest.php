<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Views\Models\IssueView;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $other = makeWorkspaceFixture(['team' => ['key' => 'OPS']]);
    $this->otherWorkspace = $other['workspace'];
    $this->otherUser = $other['user'];

    $fix = makeWorkspaceFixture();
    $this->user = $fix['user'];
    $this->workspace = $fix['workspace'];
    $this->team = $fix['team'];

    $this->teammate = User::factory()->create();
    WorkspaceMember::create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->teammate->id,
        'role' => 'member',
        'joined_at' => now(),
    ]);

    $this->as = fn (User $user, $workspace = null) => $this->actingAs($user)
        ->withSession(['current_workspace_id' => ($workspace ?? $this->workspace)->id]);

    $this->makeView = fn (array $attrs = []) => IssueView::withoutGlobalScopes()->create(array_merge([
        'workspace_id' => $this->workspace->id,
        'name' => 'My view',
        'owner_user_id' => $this->user->id,
        'scope' => 'personal',
        'filters' => ['state' => 'started'],
        'grouping' => 'status',
        'sorting' => 'priority',
        'is_favorite' => false,
    ], $attrs));
});

describe('store', function () {
    it('creates a team view bound to a team of the workspace', function () {
        ($this->as)($this->user)
            ->post(route('views.store'), [
                'name' => 'Eng board',
                'scope' => 'team',
                'team_key' => 'eng',
                'filters' => ['priority' => 1],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $view = IssueView::withoutGlobalScopes()->where('name', 'Eng board')->firstOrFail();
        expect($view->workspace_id)->toBe($this->workspace->id)
            ->and($view->owner_user_id)->toBe($this->user->id)
            ->and($view->team_id)->toBe($this->team->id)
            ->and($view->filters)->toBe(['priority' => 1]);
    });

    it('ignores a team key from another workspace', function () {
        ($this->as)($this->user)
            ->post(route('views.store'), ['name' => 'Foreign', 'scope' => 'team', 'team_key' => 'OPS'])
            ->assertRedirect();

        expect(IssueView::withoutGlobalScopes()->where('name', 'Foreign')->value('team_id'))->toBeNull();
    });

    it('validates the scope', function () {
        ($this->as)($this->user)
            ->from(route('views.index'))
            ->post(route('views.store'), ['name' => 'Bad', 'scope' => 'global'])
            ->assertSessionHasErrors('scope');
    });
});

describe('personal visibility', function () {
    it('lists personal views only to their owner', function () {
        ($this->makeView)(['name' => 'Private']);
        ($this->makeView)(['name' => 'Shared', 'scope' => 'workspace']);

        ($this->as)($this->user)->get(route('views.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('views/Index')
                ->has('views', 2));

        ($this->as)($this->teammate)->get(route('views.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('views', 1)
                ->where('views.0.name', 'Shared'));
    });

    it('hides another member personal view on show, favorite, update and delete', function () {
        $view = ($this->makeView)();

        ($this->as)($this->teammate)->get(route('views.show', ['view' => $view->id]))->assertNotFound();
        ($this->as)($this->teammate)->post(route('views.favorite', ['view' => $view->id]))->assertNotFound();
        ($this->as)($this->teammate)->patch(route('views.update', ['view' => $view->id]), ['name' => 'x'])->assertNotFound();
        ($this->as)($this->teammate)->delete(route('views.destroy', ['view' => $view->id]))->assertNotFound();

        expect($view->fresh())->not->toBeNull()
            ->and($view->fresh()->name)->toBe('My view')
            ->and($view->fresh()->is_favorite)->toBeFalse();
    });

    it('redirects the owner to the issue list with the saved filters', function () {
        $view = ($this->makeView)();

        ($this->as)($this->user)->get(route('views.show', ['view' => $view->id]))
            ->assertRedirect('/issues?state=started');
    });
});

describe('update and delete', function () {
    it('lets the owner update and delete a view', function () {
        $view = ($this->makeView)();

        ($this->as)($this->user)
            ->patch(route('views.update', ['view' => $view->id]), [
                'name' => 'Renamed',
                'scope' => 'team',
                'team_key' => 'ENG',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $fresh = $view->fresh();
        expect($fresh->name)->toBe('Renamed')
            ->and($fresh->team_id)->toBe($this->team->id);

        ($this->as)($this->user)
            ->delete(route('views.destroy', ['view' => $view->id]))
            ->assertRedirect(route('views.index'));

        expect(IssueView::withoutGlobalScopes()->find($view->id))->toBeNull();
    });

    it('lets a non-owner see and star a workspace view but not edit or delete it', function () {
        $view = ($this->makeView)(['scope' => 'workspace']);

        ($this->as)($this->teammate)->get(route('views.show', ['view' => $view->id]))->assertRedirect();
        ($this->as)($this->teammate)->post(route('views.favorite', ['view' => $view->id]))->assertRedirect();
        ($this->as)($this->teammate)->patch(route('views.update', ['view' => $view->id]), ['name' => 'x'])->assertNotFound();
        ($this->as)($this->teammate)->delete(route('views.destroy', ['view' => $view->id]))->assertNotFound();

        expect($view->fresh()->is_favorite)->toBeTrue()
            ->and($view->fresh()->name)->toBe('My view');
    });
});

describe('workspace isolation', function () {
    it('returns 404 for a view of another workspace, even a workspace-scoped one', function () {
        $foreign = ($this->makeView)([
            'workspace_id' => $this->otherWorkspace->id,
            'owner_user_id' => $this->otherUser->id,
            'scope' => 'workspace',
        ]);

        ($this->as)($this->user)->get(route('views.show', ['view' => $foreign->id]))->assertNotFound();
        ($this->as)($this->user)->post(route('views.favorite', ['view' => $foreign->id]))->assertNotFound();
        ($this->as)($this->user)->delete(route('views.destroy', ['view' => $foreign->id]))->assertNotFound();

        expect(IssueView::withoutGlobalScopes()->find($foreign->id))->not->toBeNull();
    });

    it('returns 404 even for the owner once the session points to another workspace', function () {
        $view = ($this->makeView)();
        $otherWs = makeWorkspaceFixture(['user' => [], 'team' => ['key' => 'ZZZ']])['workspace'];
        WorkspaceMember::create([
            'workspace_id' => $otherWs->id,
            'user_id' => $this->user->id,
            'role' => 'member',
            'joined_at' => now(),
        ]);

        ($this->as)($this->user, $otherWs)->delete(route('views.destroy', ['view' => $view->id]))->assertNotFound();

        expect(IssueView::withoutGlobalScopes()->find($view->id))->not->toBeNull();
    });
});
