<?php

declare(strict_types=1);

use Illuminate\Support\Str;

function registerMcpClient(string $redirect)
{
    return test()->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => [$redirect],
    ]);
}

it('registers clients that redirect to a supported assistant or to loopback', function (string $redirect) {
    registerMcpClient($redirect)->assertOk()->assertJsonPath('redirect_uris', [$redirect]);
})->with([
    'claude.ai' => ['https://claude.ai/api/mcp/auth_callback'],
    'claude.com' => ['https://claude.com/api/mcp/auth_callback'],
    'chatgpt.com' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
    'chat.openai.com' => ['https://chat.openai.com/aip/callback'],
    'localhost any port' => ['http://localhost:53682/callback'],
    '127.0.0.1 any port' => ['http://127.0.0.1:33418/oauth/callback'],
]);

it('rejects clients that redirect anywhere else', function (string $redirect) {
    registerMcpClient($redirect)
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');
})->with([
    'evil host' => ['https://evil.example.com/callback'],
    'look-alike subdomain' => ['https://claude.ai.evil.com/callback'],
    'look-alike suffix' => ['https://chatgpt.com.evil.com/cb'],
    'plain http on a real host' => ['http://claude.ai/api/mcp/auth_callback'],
    'loopback look-alike' => ['http://localhost.evil.com/cb'],
]);

it('puts the redirect host first on the consent screen, in Spanish', function () {
    usePassportTestKeys();
    $fix = makeWorkspaceFixture();
    $redirect = 'https://claude.ai/api/mcp/auth_callback';
    $clientId = registerMcpClient($redirect)->assertOk()->json('client_id');

    $verifier = Str::random(64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $this->actingAs($fix['user'])
        ->get('/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'xyz',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]))
        ->assertOk()
        ->assertSee('El acceso se enviará a')
        ->assertSee('claude.ai')
        ->assertSee($redirect)
        ->assertSee('Autorizar')
        ->assertSee($fix['user']->email);
});
