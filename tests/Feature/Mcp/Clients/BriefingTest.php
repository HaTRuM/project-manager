<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Models\User;
use App\Modules\Clients\Mcp\Tools\Briefing;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\Offer;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Issues\Models\Comment;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

function briefing(array $f, array $args = []): array
{
    return mcpToolJson(AimsServer::actingAs($f['user'])->tool(Briefing::class, $args)->assertOk());
}

beforeEach(function () {
    $f = makeOfferFixture();
    $me = $f['user']->id;
    $s = $f['states'];

    // My open work: the urgent loose task and the unprioritised internal one.
    $f['loose']->update(['assignee_user_id' => $me, 'priority' => 1]);
    $f['internal']->update(['assignee_user_id' => $me, 'priority' => 0]);
    makeIssue($f['team'], $f['workspace'], $s['Done'], ['title' => 'Ya hecha', 'assignee_user_id' => $me, 'priority' => 1]);

    // Current sprint: 1 of 2 done.
    $cycle = Cycle::query()->create(['team_id' => $f['team']->id, 'name' => 'Sprint 7', 'number' => 7, 'starts_at' => now()->subDays(3), 'ends_at' => now()->addDays(4)]);
    $f['loose']->update(['cycle_id' => $cycle->id]);
    $f['epic']->update(['cycle_id' => $cycle->id, 'workflow_state_id' => $s['Done']->id]);

    // Offer sent; the client accepted Citas online (which depends on the
    // still pending Exportaciones) two days ago.
    sendOffer($f['offer']);
    $f['pkgB']->update(['status' => 'accepted', 'decided_at' => now()->subDays(2)]);

    // Client comments: one recent, one old; plus an internal staff comment.
    Comment::query()->create(['issue_id' => $f['loose']->id, 'user_id' => $f['contact']->id, 'body' => '¿Para cuándo el PDF?', 'visibility' => 'client']);
    $old = Comment::query()->create(['issue_id' => $f['loose']->id, 'user_id' => $f['contact']->id, 'body' => 'Antiguo', 'visibility' => 'client']);
    $old->forceFill(['created_at' => now()->subDays(20)])->save();
    Comment::query()->create(['issue_id' => $f['loose']->id, 'user_id' => $me, 'body' => 'interno']);

    $this->f = $f;
});

it('briefs my tasks, the sprint, blocked packages, client news and pending offers', function () {
    $body = briefing($this->f);

    expect($body['my_tasks']['count'])->toBe(2)
        ->and(collect($body['my_tasks']['items'])->pluck('identifier')->all())
        ->toBe([$this->f['loose']->identifier(), $this->f['internal']->identifier()])
        ->and($body['my_tasks']['items'][0]['priority'])->toBe('Urgente');

    expect($body['sprints'])->toHaveCount(1)
        ->and($body['sprints'][0])->toMatchArray(['name' => 'Sprint 7', 'team' => 'ENG', 'total' => 2, 'completed' => 1]);

    expect($body['blocked_packages'])->toHaveCount(1)
        ->and($body['blocked_packages'][0]['title'])->toBe('Citas online')
        ->and($body['blocked_packages'][0]['blocked_reason'])->toContain('Exportaciones');

    expect($body['client_comments']['count'])->toBe(1)
        ->and($body['client_comments']['items'][0])->toMatchArray([
            'identifier' => $this->f['loose']->identifier(),
            'client' => 'Clínica Ejemplo SL',
            'excerpt' => '¿Para cuándo el PDF?',
        ]);

    expect($body['decisions'])->toHaveCount(1)
        ->and($body['decisions'][0])->toMatchArray(['package' => 'Citas online', 'status' => 'accepted', 'offer' => '2026-001', 'client' => 'Clínica Ejemplo SL']);

    expect($body['pending_offers'])->toHaveCount(1)
        ->and($body['pending_offers'][0])->toMatchArray(['number' => '2026-001', 'pending' => 1]);

    expect($body['summary'])
        ->toContain('2 tareas abiertas')
        ->toContain($this->f['loose']->identifier())
        ->toContain('Sprint 7')
        ->toContain('1 de 2')
        ->toContain('Citas online')
        ->toContain('Clínica Ejemplo SL')
        ->toContain('2026-001');
});

it('honours the days window', function () {
    $body = briefing($this->f, ['days' => 30]);

    expect($body['client_comments']['count'])->toBe(2);

    $body = briefing($this->f, ['days' => 1]);
    expect($body['decisions'])->toBe([]);
});

it('never mixes in another workspace', function () {
    $other = makeWorkspaceFixture(['team' => ['key' => 'OTR']]);
    $client = Client::query()->create(['workspace_id' => $other['workspace']->id, 'type' => 'empresa', 'company_name' => 'Ajena SA', 'email' => 'a@ajena.test']);
    $offer = Offer::query()->create(['workspace_id' => $other['workspace']->id, 'client_id' => $client->id, 'number' => '2026-077', 'title' => 'Ajena', 'status' => 'sent', 'sent_at' => now()]);
    $offer->packages()->create(['title' => 'Paquete ajeno', 'price_cents' => 100, 'position' => 1, 'status' => 'accepted', 'decided_at' => now()]);
    $offer->packages()->create(['title' => 'Otro ajeno', 'price_cents' => 100, 'position' => 2]);
    $issue = makeIssue($other['team'], $other['workspace'], $other['states']['Todo'], ['title' => 'Ajena', 'assignee_user_id' => $this->f['user']->id]);
    $contact = User::factory()->create();
    $contact->forceFill(['client_id' => $client->id])->save();
    Comment::query()->create(['issue_id' => $issue->id, 'user_id' => $contact->id, 'body' => 'secreto', 'visibility' => 'client']);

    $body = briefing($this->f);

    expect($body['my_tasks']['count'])->toBe(2)
        ->and($body['client_comments']['count'])->toBe(1)
        ->and($body['decisions'])->toHaveCount(1)
        ->and($body['pending_offers'])->toHaveCount(1)
        ->and(json_encode($body))->not->toContain('jena');
});

it('says when there is nothing on the plate', function () {
    $f = makeWorkspaceFixture();

    $body = briefing($f);

    expect($body['summary'])->toContain('No tienes tareas abiertas');
});
