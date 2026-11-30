<?php

declare(strict_types=1);

use App\Modules\Issues\Models\Comment;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->f = makeClientFixture();
    $this->actingAs($this->f['user'])->withSession(['current_workspace_id' => $this->f['workspace']->id]);
});

it('adds an internal comment by default', function () {
    $issue = $this->f['loose'];

    $this->post('/issues/'.$issue->identifier().'/comments', ['body' => 'Revisar con diseño'])
        ->assertRedirect();

    $c = Comment::query()->where('issue_id', $issue->id)->sole();
    expect($c->visibility)->toBe('internal')
        ->and($c->user_id)->toBe($this->f['user']->id);
});

it('can mark a comment as visible to the client', function () {
    $issue = $this->f['loose'];

    $this->post('/issues/'.$issue->identifier().'/comments', ['body' => 'Listo para revisar', 'visibility' => 'client'])
        ->assertRedirect();

    expect(Comment::query()->where('issue_id', $issue->id)->sole()->visibility)->toBe('client');
});

it('validates body and visibility', function () {
    $issue = $this->f['loose'];

    $this->post('/issues/'.$issue->identifier().'/comments', ['body' => ''])->assertSessionHasErrors('body');
    $this->post('/issues/'.$issue->identifier().'/comments', ['body' => 'x', 'visibility' => 'public'])
        ->assertSessionHasErrors('visibility');
});

it('404s for an issue of another workspace', function () {
    $other = makeWorkspaceFixture(['team' => ['key' => 'OTH']]);
    $foreign = makeIssue($other['team'], $other['workspace'], $other['states']['Todo']);
    app()->instance('current.workspace', $this->f['workspace']);

    $this->post('/issues/'.$foreign->identifier().'/comments', ['body' => 'x'])->assertNotFound();
    expect(Comment::query()->count())->toBe(0);
});

it('exposes comment visibility on the issue page', function () {
    $issue = $this->f['loose'];
    Comment::query()->create(['issue_id' => $issue->id, 'user_id' => $this->f['user']->id, 'body' => 'hola', 'visibility' => 'client']);

    $this->get('/issues/'.$issue->identifier())
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('comments.0.visibility', 'client')
            ->where('issue.project.has_client', true)
        );
});
