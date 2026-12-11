<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Models\User;
use App\Modules\Agents\Jobs\DeliverAgentWebhook;
use App\Modules\Agents\Mcp\Tools\IssuesNext;
use App\Modules\Agents\Support\AgentProvisioner;
use App\Modules\Clients\Models\Client;
use App\Modules\Issues\Mcp\Tools\IssuesCreate;
use App\Modules\Issues\Mcp\Tools\IssuesResources;
use App\Modules\Issues\Mcp\Tools\IssuesUpdate;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\InboxFeed;
use App\Modules\Issues\Support\IssueLinks;
use App\Modules\Projects\Models\Project;
use App\Modules\Review\Mcp\Tools\DecisionsRecord;
use App\Modules\Review\Mcp\Tools\IssuesSubmit;
use App\Modules\Review\Mcp\Tools\MetricsGet;
use App\Modules\Review\Mcp\Tools\ReviewsDecide;
use App\Modules\Review\Mcp\Tools\VariantsCreate;
use App\Modules\Review\Models\Decision;
use App\Modules\Review\Models\Delivery;
use App\Modules\Review\Support\Criteria;
use App\Modules\Review\Support\EvidenceMedia;
use App\Modules\Review\Support\ReviewService;
use App\Modules\Review\Support\Variants;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Laravel\Passport\Passport;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

function rTool(User $user, string $tool, array $args = []): array
{
    return mcpToolJson(AimsServer::actingAs($user)->tool($tool, $args)->assertOk()->assertHasNoErrors());
}

function tinyPng(): UploadedFile
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    $path = tempnam(sys_get_temp_dir(), 'png');
    file_put_contents($path, $png);

    return new UploadedFile($path, 'captura.png', 'image/png', null, true);
}

beforeEach(function () {
    $this->f = makeWorkspaceFixture();
    $this->ws = $this->f['workspace'];
    $this->owner = $this->f['user'];
    $this->s = $this->f['states'];
    $this->agent = app(AgentProvisioner::class)->create($this->ws, $this->owner, 'Claude Code', null)['agent'];
    $this->issue = makeIssue($this->f['team'], $this->ws, $this->s['Todo'], ['assignee_user_id' => $this->agent->id]);
    $this->id = 'ENG-'.$this->issue->number;
    Criteria::replace($this->issue, ['Dado un usuario, cuando reserva, entonces recibe email', '- Funciona en iPad']);
});

it('creates an issue with criteria instead of a plan and stores them as rows', function () {
    $body = rTool($this->owner, IssuesCreate::class, [
        'team_key' => 'ENG', 'title' => 'Nueva', 'appetite' => 'tarde',
        'acceptance_criteria' => ['Given x, When y, Then z'],
    ]);
    $issue = Issue::query()->where('title', 'Nueva')->firstOrFail();

    expect($body['identifier'])->toStartWith('ENG-')
        ->and(Criteria::of($issue))->toHaveCount(1)
        ->and($issue->appetite)->toBe('tarde');
});

it('lets issues-update set criteria in place of a plan', function () {
    $body = rTool($this->owner, IssuesUpdate::class, ['identifier' => $this->id, 'acceptance_criteria' => ['Uno', 'Dos', 'Tres']]);

    expect(array_column($body['acceptance_criteria'], 'text'))->toBe(['Uno', 'Dos', 'Tres']);
});

it('runs the loop: claim, submit with evidence, out of the queue, returned, back with feedback, approved', function () {
    Queue::fake();
    $next = rTool($this->agent, IssuesNext::class);
    expect($next['acceptance_criteria'])->toHaveCount(2)
        ->and(array_column($next['acceptance_criteria'], 'text'))->toContain('Funciona en iPad');
    [$c1, $c2] = $next['acceptance_criteria'];

    // Evidence is required when there are criteria, and must match them.
    AimsServer::actingAs($this->agent)->tool(IssuesSubmit::class, ['identifier' => $this->id, 'summary' => 'Hecho'])->assertHasErrors();
    AimsServer::actingAs($this->agent)->tool(IssuesSubmit::class, ['identifier' => $this->id, 'summary' => 'Hecho',
        'evidence' => [['criterion_id' => 999999, 'met' => true]]])->assertHasErrors();

    $sub = rTool($this->agent, IssuesSubmit::class, [
        'identifier' => $this->id, 'summary' => 'Hecho', 'preview_url' => 'https://pr-1.example.com',
        'evidence' => [['criterion_id' => $c1['id'], 'met' => true, 'note' => 'test verde'], ['criterion' => 'funciona en ipad', 'met' => false]],
    ]);
    $inbox = app(InboxFeed::class)->for($this->owner, $this->ws);
    expect(collect($inbox)->pluck('issue.id'))->toContain($this->issue->id);
    expect($sub['summary'])->toContain('1 criterio(s) sin cumplir')
        ->and($sub['upload']['curl'])->toContain('/api/deliveries/')
        ->and($this->issue->fresh()->in_review_since)->not->toBeNull()
        ->and(rTool($this->agent, IssuesNext::class)['mode'])->toBe('empty');

    // Agents can't sign off.
    AimsServer::actingAs($this->agent)->tool(ReviewsDecide::class, ['identifier' => $this->id, 'decision' => 'approve'])->assertHasErrors();

    rTool($this->owner, ReviewsDecide::class, ['identifier' => $this->id, 'decision' => 'return', 'feedback' => 'Falla en iPad']);
    Queue::assertPushed(DeliverAgentWebhook::class, fn ($j) => $j->event === 'delivery.returned');
    $back = rTool($this->agent, IssuesNext::class);
    expect($back['mode'])->toBe('resume')
        ->and($back['last_review']['feedback'])->toBe('Falla en iPad');

    rTool($this->agent, IssuesSubmit::class, ['identifier' => $this->id, 'summary' => 'Arreglado',
        'evidence' => [['criterion_id' => $c1['id']], ['criterion_id' => $c2['id']]]]);
    rTool($this->owner, ReviewsDecide::class, ['identifier' => $this->id, 'decision' => 'approve']);

    expect($this->issue->fresh()->workflow_state_id)->toBe($this->s['Done']->id)
        ->and($this->issue->fresh()->in_review_since)->toBeNull()
        ->and(Delivery::query()->where('issue_id', $this->issue->id)->orderBy('id')->pluck('status')->all())->toBe(['returned', 'approved']);

    $m = rTool($this->owner, MetricsGet::class);
    expect($m['approved'])->toBe(1)->and($m['first_pass_rate'])->toEqual(0)->and($m['avg_rounds'])->toEqual(2);
});

it('creates variants, compares and records the decision keeping the losers', function () {
    Queue::fake();
    $grok = app(AgentProvisioner::class)->create($this->ws, $this->owner, 'Grok', null)['agent'];
    $v = rTool($this->owner, VariantsCreate::class, ['identifier' => $this->id, 'assignees' => ['Claude Code', 'Grok', 'me']]);
    expect(array_column($v['variants'], 'label'))->toBe(['A', 'B', 'C']);
    $b = Issue::query()->where('parent_issue_id', $this->issue->id)->where('variant_label', 'B')->firstOrFail();
    expect($b->assignee_user_id)->toBe($grok->id)->and(Criteria::of($b))->toHaveCount(2);
    Queue::assertPushed(DeliverAgentWebhook::class, fn ($j) => $j->event === 'issue.assigned' && $j->agentId === $grok->id);

    // The intent itself leaves Claude's queue: it gets its variant.
    expect(rTool($this->agent, IssuesNext::class)['issue']['title'])->toEndWith('· variante A');

    // Variant B is delivered with a screenshot.
    $crit = array_column(Criteria::of($b), 'id');
    app(ReviewService::class)->submit($b, $grok, 'Versión B', null, array_map(fn ($id) => ['criterion_id' => $id], $crit));
    $deliveryB = Delivery::query()->where('issue_id', $b->id)->firstOrFail();
    EvidenceMedia::attach($deliveryB, tinyPng(), 'Pantalla B');

    AimsServer::actingAs($grok)->tool(DecisionsRecord::class, ['identifier' => $this->id, 'winner' => 'B', 'rationale' => 'x'])->assertHasErrors();
    rTool($this->owner, DecisionsRecord::class, ['identifier' => $this->id, 'winner' => 'b', 'rationale' => 'Se entiende mejor en el iPad']);

    $variants = Issue::query()->where('parent_issue_id', $this->issue->id)->get()->keyBy('variant_label');
    expect($variants['B']->workflow_state_id)->toBe($this->s['Done']->id)
        ->and($variants['A']->workflow_state_id)->toBe($this->s['Canceled']->id)
        ->and($this->issue->fresh()->workflow_state_id)->toBe($this->s['Done']->id)
        ->and(Decision::query()->first()->rationale)->toBe('Se entiende mejor en el iPad')
        ->and($deliveryB->fresh()->getMedia('evidence'))->toHaveCount(1);
});

it('lets the agent upload a screenshot with its token and serves it inline with Range support', function () {
    $d = app(ReviewService::class)->submit($this->issue, $this->agent, 'x', null, []);
    Passport::actingAs($this->agent, ['mcp']);

    $res = $this->post("/api/deliveries/{$d->id}/media", ['file' => tinyPng(), 'caption' => 'Final'], ['Accept' => 'application/json'])->assertCreated();

    // Not an image or video → refused, whatever the client says.
    $fake = UploadedFile::fake()->createWithContent('x.png', '<svg onload="alert(1)"></svg>');
    $this->post("/api/deliveries/{$d->id}/media", ['file' => $fake], ['Accept' => 'application/json'])->assertStatus(422);

    $this->actingAs($this->owner, 'web');
    $mediaId = $res->json('id');
    $this->get("/review/media/{$mediaId}")->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get("/review/media/{$mediaId}", ['Range' => 'bytes=0-3'])->assertStatus(206);
});

it('shows shared delivery media to the right client only', function () {
    $client = Client::query()->create(['workspace_id' => $this->ws->id, 'type' => 'persona', 'first_name' => 'A', 'email' => 'a@a.test']);
    $other = Client::query()->create(['workspace_id' => $this->ws->id, 'type' => 'persona', 'first_name' => 'B', 'email' => 'b@b.test']);
    $project = Project::query()->create(['workspace_id' => $this->ws->id, 'client_id' => $client->id, 'name' => 'P', 'slug' => 'p', 'state' => 'started', 'creator_user_id' => $this->owner->id]);
    $this->issue->update(['project_id' => $project->id]);
    $d = app(ReviewService::class)->submit($this->issue, $this->agent, 'x', null, []);
    $media = EvidenceMedia::attach($d, tinyPng(), null);

    $contact = User::factory()->create();
    $contact->forceFill(['client_id' => $client->id])->save();
    $stranger = User::factory()->create();
    $stranger->forceFill(['client_id' => $other->id])->save();

    $this->actingAs($contact)->get("/review/media/{$media->id}")->assertNotFound();
    $d->update(['shared_with_client' => true]);
    $this->actingAs($contact)->get("/review/media/{$media->id}")->assertOk();
    $this->actingAs($stranger)->get("/review/media/{$media->id}")->assertNotFound();
});

it('shows Para decidir and lets guests look but not decide', function () {
    app(ReviewService::class)->submit($this->issue, $this->agent, 'Hecho', null, []);
    $this->actingAs($this->owner)->get('/decide')->assertOk()
        ->assertInertia(fn ($p) => $p->component('decide/Index')->has('reviews', 1)->where('can_decide', true));

    $guest = User::factory()->create();
    WorkspaceMember::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $guest->id, 'role' => 'guest', 'joined_at' => now()]);
    $d = Delivery::query()->firstOrFail();
    $this->actingAs($guest)->post("/deliveries/{$d->id}/approve")->assertForbidden();
    expect($d->fresh()->status)->toBe('submitted');
});

it('lets the client see a shared delivery and give a verdict that does not complete the issue', function () {
    $f = makeClientFixture();
    $issue = $f['loose'];
    $id = $issue->identifier();
    $hidden = app(ReviewService::class)->submit($issue, $f['user'], 'Borrador interno', null, []);
    $this->actingAs($f['contact'])->get("/portal/tareas/{$id}")->assertOk()
        ->assertInertia(fn ($p) => $p->has('deliveries', 0));

    $shown = app(ReviewService::class)->submit($issue, $f['user'], 'Así queda', 'https://demo.example.com', []);
    $shown->update(['shared_with_client' => true]);
    $this->actingAs($f['contact'])->get("/portal/tareas/{$id}")->assertOk()
        ->assertInertia(fn ($p) => $p->has('deliveries', 1)->where('deliveries.0.summary', 'Así queda'));

    $this->actingAs($f['contact'])->post("/portal/tareas/{$id}/entregas/{$hidden->id}/veredicto", ['verdict' => 'approved'])->assertNotFound();
    $this->actingAs($f['contact'])->post("/portal/tareas/{$id}/entregas/{$shown->id}/veredicto", ['verdict' => 'changes'])->assertSessionHasErrors('note');
    $this->actingAs($f['contact'])->post("/portal/tareas/{$id}/entregas/{$shown->id}/veredicto", ['verdict' => 'approved'])->assertRedirect();

    expect($shown->fresh()->client_verdict)->toBe('approved')
        ->and($shown->fresh()->status)->toBe('submitted')
        ->and($issue->fresh()->in_review_since)->not->toBeNull();
});

it('hides variant subtasks from the client portal', function () {
    $f = makeClientFixture();
    $intent = $f['loose'];
    $made = app(Variants::class)->create($intent, $f['user'], 2, [], null);
    $variant = $made->first();

    $this->actingAs($f['contact'])->get('/portal/tareas/'.$intent->identifier())->assertOk();
    $this->actingAs($f['contact'])->get('/portal/tareas/'.$variant->identifier())->assertNotFound();
    $this->actingAs($f['contact'])->get('/portal/proyectos/'.$f['project']->slug)->assertOk()
        ->assertDontSee('variante A');
});

it('carries the links from the agent to the issue, Para decidir and the next round, never to the client', function () {
    $issue = makeIssue($this->f['team'], $this->ws, $this->s['In Progress'], ['title' => 'Agenda', 'assignee_user_id' => $this->agent->id, 'creator_user_id' => $this->owner->id]);
    $issue->forceFill(['started_at' => now()])->save();
    $id = $issue->identifier();

    expect(rTool($this->agent, IssuesSubmit::class, ['identifier' => $id, 'summary' => 'Sin enlace'])['tip'])->toContain('probar');

    rTool($this->agent, IssuesResources::class, ['action' => 'add', 'identifier' => $id, 'name' => 'Maqueta', 'url' => 'https://figma.test/z', 'kind' => 'diseno']);
    $sub = rTool($this->agent, IssuesSubmit::class, ['identifier' => $id, 'summary' => 'Hecho', 'preview_url' => 'https://pr-9.test']);
    expect($sub['tip'])->toBeNull();

    $this->actingAs($this->owner)->get("/issues/{$id}")->assertInertia(fn ($p) => $p->has('issue.resources', 2));
    $this->actingAs($this->owner)->get('/decide')->assertInertia(fn ($p) => $p
        ->where('reviews.0.preview_url', 'https://pr-9.test')->has('reviews.0.links', 1)->where('reviews.0.links.0.kind', 'diseno'));

    rTool($this->owner, ReviewsDecide::class, ['identifier' => $id, 'decision' => 'return', 'feedback' => 'Otra vuelta']);
    expect(collect(rTool($this->agent, IssuesNext::class)['links'])->pluck('url')->all())->toBe(['https://pr-9.test', 'https://figma.test/z']);

    $c = makeClientFixture();
    IssueLinks::save($c['loose'], 'Interno', 'https://interno.test', 'probar', $c['user']->id);
    $this->actingAs($c['contact'])->get("/portal/tareas/{$c['loose']->identifier()}")->assertOk()->assertDontSee('interno.test');
});
