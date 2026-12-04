<?php

declare(strict_types=1);

use Laravel\Passport\Passport;

beforeEach(function () {
    usePassportTestKeys();
});

function pingMcp()
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
}

it('accepts tokens carrying the mcp or mcp:use scope', function (string $scope) {
    $fix = makeWorkspaceFixture();
    Passport::actingAs($fix['user'], [$scope]);

    pingMcp()->assertOk();
})->with(['mcp', 'mcp:use']);

it('refuses a token without an MCP scope', function () {
    $fix = makeWorkspaceFixture();
    Passport::actingAs($fix['user'], ['other']);

    pingMcp()->assertForbidden();
});

it('rate-limits each user to 120 calls a minute', function () {
    $fix = makeWorkspaceFixture();
    Passport::actingAs($fix['user'], ['mcp']);

    foreach (range(1, 120) as $i) {
        pingMcp()->assertOk();
    }

    pingMcp()->assertTooManyRequests();
});
