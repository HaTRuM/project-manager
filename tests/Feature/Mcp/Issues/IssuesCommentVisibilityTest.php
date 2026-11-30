<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Issues\Mcp\Tools\IssuesComment;
use App\Modules\Issues\Mcp\Tools\IssuesGet;
use App\Modules\Issues\Models\Comment;

if (! function_exists('mcpToolJson')) {
    function mcpToolJson(object $response): array
    {
        $method = new ReflectionMethod($response, 'content');
        $method->setAccessible(true);

        return json_decode(implode('', $method->invoke($response)), true) ?: [];
    }
}

beforeEach(function () {
    $this->f = makeClientFixture();
});

it('keeps comments internal by default', function () {
    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])->tool(IssuesComment::class, [
        'identifier' => $this->f['loose']->identifier(), 'body' => 'Nota interna',
    ])->assertOk());

    expect(Comment::query()->sole()->visibility)->toBe('internal')
        ->and($body['visibility'])->toBe('internal');
});

it('posts a comment the client sees in the portal', function () {
    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])->tool(IssuesComment::class, [
        'identifier' => $this->f['loose']->identifier(), 'body' => 'Lo tenemos el viernes', 'visibility' => 'client',
    ])->assertOk());

    expect(Comment::query()->sole()->visibility)->toBe('client')
        ->and($body['visibility'])->toBe('client')
        ->and($body['summary'])->toContain('Clínica Ejemplo SL');
});

it('rejects an unknown visibility', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesComment::class, [
        'identifier' => $this->f['loose']->identifier(), 'body' => 'x', 'visibility' => 'public',
    ])->assertHasErrors(['visibilidad']);

    expect(Comment::query()->count())->toBe(0);
});

it('refuses a client comment on a task no client can see', function () {
    AimsServer::actingAs($this->f['user'])->tool(IssuesComment::class, [
        'identifier' => $this->f['internal']->identifier(), 'body' => 'x', 'visibility' => 'client',
    ])->assertHasErrors(['no pertenece a ningún proyecto de cliente']);

    expect(Comment::query()->count())->toBe(0);
});

it('issues-get shows who can see each comment', function () {
    Comment::query()->create(['issue_id' => $this->f['loose']->id, 'user_id' => $this->f['contact']->id, 'body' => '¿Cuándo?', 'visibility' => 'client']);
    Comment::query()->create(['issue_id' => $this->f['loose']->id, 'user_id' => $this->f['user']->id, 'body' => 'interno']);

    $body = mcpToolJson(AimsServer::actingAs($this->f['user'])->tool(IssuesGet::class, [
        'identifier' => $this->f['loose']->identifier(),
    ])->assertOk());

    expect(collect($body['comments'])->pluck('visibility')->all())->toBe(['client', 'internal'])
        ->and($body['comments'][0]['from_client'])->toBeTrue()
        ->and($body['comments'][1]['from_client'])->toBeFalse();
});
