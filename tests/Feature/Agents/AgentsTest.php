<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Models\User;
use App\Modules\Agents\Jobs\DeliverAgentWebhook;
use App\Modules\Agents\Mcp\Tools\AgentsList;
use App\Modules\Agents\Mcp\Tools\AgentsQueueOrder;
use App\Modules\Agents\Mcp\Tools\IssuesAsk;
use App\Modules\Agents\Mcp\Tools\IssuesHandoff;
use App\Modules\Agents\Mcp\Tools\IssuesNext;
use App\Modules\Agents\Support\AgentProvisioner;
use App\Modules\Agents\Support\AgentQueue;
use App\Modules\Agents\Support\WebhookTarget;
use App\Modules\Clients\Models\Client;
use App\Modules\Issues\Mcp\Tools\IssuesUpdate;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\IssueRelation;
use App\Modules\Issues\Models\IssueSubscription;
use App\Modules\Issues\Support\IssueStarter;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

function agentTool(User $user, string $tool, array $args = []): array
{
    return mcpToolJson(AimsServer::actingAs($user)->tool($tool, $args)->assertOk()->assertHasNoErrors());
}

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    $this->ws = $this->f['workspace'];
    $this->owner = $this->f['user'];
    $this->agent = app(AgentProvisioner::class)->create($this->ws, $this->owner, 'Claude Code', 'Desarrolla')['agent'];
    $this->s = $this->f['states'];
});

it('creates the agent as a plain member with an .invalid address and an MCP token', function () {
    $res = app(AgentProvisioner::class)->create($this->ws, $this->owner, 'Grok', null);

    expect($res['agent']->is_agent)->toBeTrue()
        ->and($res['agent']->email)->toEndWith('@agents.invalid')
        ->and($res['token'])->toBeString()->not->toBeEmpty()
        ->and(WorkspaceMember::query()->where('user_id', $res['agent']->id)->value('role'))->toBe('member');

    expect(fn () => app(AgentProvisioner::class)->create($this->ws, $this->owner, 'claude CODE', null))
        ->toThrow(ValidationException::class);
});

it('never lets an agent sign in to the web', function () {
    $this->agent->forceFill(['password' => 'secreto-123'])->save();

    $this->post('/login', ['email' => $this->agent->email, 'password' => 'secreto-123']);

    $this->assertGuest();
});

it('assigns by agent name, ignoring case and accents, and refuses an ambiguous name', function () {
    $issue = makeIssue($this->f['team'], $this->ws, $this->s['Todo']);

    agentTool($this->owner, IssuesUpdate::class, ['identifier' => "ENG-{$issue->number}", 'assignee' => 'claude code', 'skip_plan' => true]);
    expect($issue->fresh()->assignee_user_id)->toBe($this->agent->id);

    // Two agents with the same normalised name (bypassing the provisioner) → no guess.
    $twin = User::factory()->create(['name' => 'Clàude Code', 'is_agent' => true]);
    WorkspaceMember::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $twin->id, 'role' => 'member', 'joined_at' => now()]);
    $other = makeIssue($this->f['team'], $this->ws, $this->s['Todo']);
    AimsServer::actingAs($this->owner)
        ->tool(IssuesUpdate::class, ['identifier' => "ENG-{$other->number}", 'assignee' => 'Claude Code', 'skip_plan' => true])
        ->assertHasErrors();
    expect($other->fresh()->assignee_user_id)->toBeNull();
});

it('claims the highest-priority ready issue, skipping blocked ones', function () {
    $blocker = makeIssue($this->f['team'], $this->ws, $this->s['Todo'], ['title' => 'Bloqueante']);
    $blocked = makeIssue($this->f['team'], $this->ws, $this->s['Todo'], ['title' => 'Urgente bloqueada', 'priority' => 1, 'assignee_user_id' => $this->agent->id]);
    IssueRelation::query()->create(['source_issue_id' => $blocker->id, 'target_issue_id' => $blocked->id, 'type' => 'blocks']);
    $low = makeIssue($this->f['team'], $this->ws, $this->s['Todo'], ['title' => 'Baja', 'priority' => 4, 'assignee_user_id' => $this->agent->id]);
    $high = makeIssue($this->f['team'], $this->ws, $this->s['Backlog'], ['title' => 'Alta', 'priority' => 2, 'assignee_user_id' => $this->agent->id]);

    $body = agentTool($this->agent, IssuesNext::class);

    expect($body['mode'])->toBe('claimed')
        ->and($body['issue']['title'])->toBe('Alta')
        ->and($body['skipped'][0])->toContain('bloqueada por ENG-'.$blocker->number)
        ->and($high->fresh()->workflow_state_id)->toBe($this->s['In Progress']->id);

    // Asking again resumes the started one instead of claiming more.
    expect(agentTool($this->agent, IssuesNext::class)['mode'])->toBe('resume')
        ->and($low->fresh()->workflow_state_id)->toBe($this->s['Todo']->id);
});

it('lets only one caller win the claim on the same issue', function () {
    $issue = makeIssue($this->f['team'], $this->ws, $this->s['Todo'], ['assignee_user_id' => $this->agent->id]);
    $stale = $issue->fresh();

    expect(app(IssueStarter::class)->start($issue->fresh(), $this->agent, 'b')['changed'])->toBeTrue();
    // A second caller still holding the old state loses.
    expect(app(IssueStarter::class)->start($stale, $this->agent, 'b'))->toMatchArray(['changed' => false, 'lost' => true]);
});

it('passes on the workspace and project instructions with the issue', function () {
    $this->ws->forceFill(['agent_instructions' => 'Abre PR contra master.'])->save();
    makeIssue($this->f['team'], $this->ws, $this->s['Todo'], ['assignee_user_id' => $this->agent->id]);

    expect(agentTool($this->agent, IssuesNext::class)['instructions']['workspace'])->toBe('Abre PR contra master.');
});

it('asks as an internal comment, notifies the human who assigned it, and waits for a teammate', function () {
    Queue::fake();
    $issue = makeIssue($this->f['team'], $this->ws, $this->s['Todo']);
    agentTool($this->owner, IssuesUpdate::class, ['identifier' => "ENG-{$issue->number}", 'assignee' => 'Claude Code', 'skip_plan' => true]);
    agentTool($this->agent, IssuesNext::class);

    $body = agentTool($this->agent, IssuesAsk::class, ['identifier' => "ENG-{$issue->number}", 'question' => '¿MySQL o Postgres?']);

    $question = Comment::query()->where('issue_id', $issue->id)->latest('id')->first();
    expect($body['notified'])->toBe([$this->owner->name])
        ->and($question->visibility)->toBe('internal')
        ->and($question->is_question)->toBeTrue()
        ->and($issue->fresh()->waiting_reply_since)->not->toBeNull()
        ->and(IssueSubscription::query()->where('issue_id', $issue->id)->where('user_id', $this->owner->id)->exists())->toBeTrue();

    // While waiting, issues-next does not hand it back.
    expect(agentTool($this->agent, IssuesNext::class)['mode'])->toBe('empty');

    // A client contact's comment is not an answer…
    $client = User::factory()->create();
    $client->forceFill(['client_id' => Client::query()->create([
        'workspace_id' => $this->ws->id, 'type' => 'persona', 'first_name' => 'C', 'email' => 'c@c.test',
    ])->id])->save();
    Comment::query()->create(['issue_id' => $issue->id, 'user_id' => $client->id, 'body' => 'yo qué sé', 'visibility' => 'public']);
    expect($issue->fresh()->waiting_reply_since)->not->toBeNull();

    // …a teammate's is, and the agent gets a webhook job and the issue back.
    Comment::query()->create(['issue_id' => $issue->id, 'user_id' => $this->owner->id, 'body' => 'Postgres', 'visibility' => 'internal']);
    expect($issue->fresh()->waiting_reply_since)->toBeNull();
    Queue::assertPushed(DeliverAgentWebhook::class, fn ($job) => $job->event === 'question.answered' && $job->payload['answer'] === 'Postgres');

    $next = agentTool($this->agent, IssuesNext::class);
    expect($next['mode'])->toBe('resume')
        ->and(collect($next['comments'])->last()['body'])->toBe('Postgres');
});

it('queues a webhook when a human assigns an issue to an agent', function () {
    Queue::fake();
    $issue = makeIssue($this->f['team'], $this->ws, $this->s['Todo']);

    agentTool($this->owner, IssuesUpdate::class, ['identifier' => "ENG-{$issue->number}", 'assignee' => 'Claude Code', 'skip_plan' => true]);

    Queue::assertPushed(DeliverAgentWebhook::class, fn ($job) => $job->event === 'issue.assigned'
        && $job->agentId === $this->agent->id
        && $job->payload['issue']['identifier'] === "ENG-{$issue->number}");
});

it('refuses webhooks to internal addresses', function (string $url) {
    app()->instance('agents.dns', fn () => ['93.184.216.34']);
    expect(WebhookTarget::problem($url))->not->toBeNull();
})->with([
    'http' => ['http://example.com/hook'],
    'loopback' => ['https://127.0.0.1/hook'],
    'private' => ['https://10.0.0.5/hook'],
    'tailscale' => ['https://100.101.1.2/hook'],
    'link-local' => ['https://169.254.169.254/latest'],
    'other port' => ['https://example.com:5001/hook'],
]);

it('refuses a hostname that resolves to an internal address', function () {
    app()->instance('agents.dns', fn () => ['100.64.0.1']);
    expect(WebhookTarget::problem('https://bot.example.com/hook'))->toContain('interna');

    app()->instance('agents.dns', fn () => ['93.184.216.34']);
    expect(WebhookTarget::problem('https://bot.example.com/hook'))->toBeNull();
});

it('signs the webhook body with the agent secret', function () {
    app()->instance('agents.dns', fn () => ['93.184.216.34']);
    $secret = app(AgentProvisioner::class)->setWebhook($this->agent, 'https://bot.example.com/hook');
    Http::fake(['bot.example.com/*' => Http::response('', 204)]);

    (new DeliverAgentWebhook($this->agent->id, 'issue.assigned', ['issue' => ['identifier' => 'ENG-1']]))->handle();

    Http::assertSent(function (HttpRequest $r) use ($secret) {
        preg_match('/^t=(\d+),v1=([a-f0-9]{64})$/', $r->header('X-AIMS-Signature')[0], $m);

        return $m !== [] && hash_equals(hash_hmac('sha256', $m[1].'.'.$r->body(), $secret), $m[2])
            && $r->header('X-AIMS-Event')[0] === 'issue.assigned'
            && ! str_contains($r->body(), 'Bearer');
    });
});

it('lists agents with their queue', function () {
    makeIssue($this->f['team'], $this->ws, $this->s['Todo'], ['assignee_user_id' => $this->agent->id]);

    $body = agentTool($this->owner, AgentsList::class);

    expect($body['agents'][0]['name'])->toBe('Claude Code')
        ->and($body['agents'][0]['queued'])->toHaveCount(1);
});

it('shows the team board to members and lets only admins create agents', function () {
    $this->actingAs($this->owner)->get('/agents')->assertOk()
        ->assertInertia(fn ($p) => $p->component('agents/Index')
            ->has('agents', 1)->has('people', 1)->where('can_manage', true));

    $member = User::factory()->create();
    WorkspaceMember::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $member->id, 'role' => 'member', 'joined_at' => now()]);
    $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()])
        ->post('/agents', ['name' => 'Intruso'])->assertForbidden();
    expect(User::query()->where('name', 'Intruso')->exists())->toBeFalse();
});

it('lets the analyst hand its analysis to a more executive agent, with a note', function () {
    $analyst = app(AgentProvisioner::class)->create($this->ws, $this->owner, 'Analista', null)['agent'];
    $issue = makeIssue($this->f['team'], $this->ws, $this->s['In Progress'], ['title' => 'Analizar caja', 'assignee_user_id' => $analyst->id]);
    $other = makeIssue($this->f['team'], $this->ws, $this->s['Todo'], ['title' => 'Otra', 'assignee_user_id' => $this->agent->id]);

    $res = agentTool($analyst, IssuesHandoff::class, [
        'identifier' => $issue->identifier(), 'to' => 'Claude Code', 'position' => 'top',
        'note' => 'Análisis hecho en el plan. Toca implementar el cierre teórico.',
    ]);

    $issue->refresh();
    expect($res['to'])->toBe('Claude Code')
        ->and($issue->assignee_user_id)->toBe($this->agent->id)
        ->and($issue->workflowState->type)->toBe('unstarted')
        ->and(Comment::query()->where('issue_id', $issue->id)->latest('id')->value('body'))->toContain('Análisis hecho');

    // It is first in the developer's queue.
    $next = agentTool($this->agent, IssuesNext::class);
    expect($next['issue']['identifier'])->toBe($issue->identifier());

    // Planning someone else's queue.
    $third = makeIssue($this->f['team'], $this->ws, $this->s['Todo'], ['title' => 'Tercera', 'assignee_user_id' => $this->agent->id]);
    $order = agentTool($analyst, AgentsQueueOrder::class, [
        'owner' => 'Claude Code', 'order' => [$third->identifier(), $other->identifier(), 'EQ-999'],
    ]);
    expect($order['ordered'])->toBe([$third->identifier(), $other->identifier()])
        ->and(app(AgentQueue::class)->queued($this->ws, $this->agent->id)->first()->id)->toBe($third->id);
});

it('does not hand off an issue in review or without a note', function () {
    $issue = makeIssue($this->f['team'], $this->ws, $this->s['In Progress'], ['assignee_user_id' => $this->agent->id]);
    $issue->forceFill(['in_review_since' => now()])->save();

    AimsServer::actingAs($this->agent)->tool(IssuesHandoff::class, [
        'identifier' => $issue->identifier(), 'to' => 'me', 'note' => 'Hecho todo el análisis previo.',
    ])->assertHasErrors();
    AimsServer::actingAs($this->agent)->tool(IssuesHandoff::class, [
        'identifier' => $issue->identifier(), 'to' => 'me', 'note' => 'x',
    ])->assertHasErrors();
});
