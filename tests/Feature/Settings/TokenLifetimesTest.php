<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

beforeEach(function () {
    usePassportTestKeys();
});

it('issues one-hour OAuth access tokens renewable for 30 days', function () {
    $now = now();

    expect($now->copy()->add(Passport::tokensExpireIn())->diffInMinutes($now, true))->toEqual(60)
        ->and($now->copy()->add(Passport::refreshTokensExpireIn())->diffInDays($now, true))->toEqual(30);
});

it('keeps personal tokens at one year and reports that expiry', function () {
    $fix = makeWorkspaceFixture();

    $json = $this->actingAs($fix['user'])
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(route('settings.developer.tokens.store'), ['name' => 'Herdr'])
        ->assertCreated()
        ->json();

    expect((int) round(now()->diffInDays($json['expires_at'])))->toBe(365);
});

/** An OAuth access token for a Claude-like client, already expired. */
function expiredAccessToken(User $user, string $clientName, ?DateTimeInterface $refreshExpiresAt): void
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        $clientName, ['https://claude.ai/api/mcp/auth_callback'], false,
    );
    $id = Str::random(80);

    DB::table('oauth_access_tokens')->insert([
        'id' => $id, 'user_id' => $user->id, 'client_id' => $client->id, 'name' => null,
        'scopes' => json_encode(['mcp']), 'revoked' => false,
        'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2), 'expires_at' => now()->subHour(),
    ]);

    if ($refreshExpiresAt !== null) {
        DB::table('oauth_refresh_tokens')->insert([
            'id' => Str::random(80), 'access_token_id' => $id, 'revoked' => false, 'expires_at' => $refreshExpiresAt,
        ]);
    }
}

it('still lists a client whose access token expired while its refresh token lives', function () {
    $fix = makeWorkspaceFixture();
    expiredAccessToken($fix['user'], 'Claude idle', now()->addDays(20));
    expiredAccessToken($fix['user'], 'Claude gone', now()->subDay());
    expiredAccessToken($fix['user'], 'No refresh', null);

    $this->actingAs($fix['user'])
        ->get(route('settings.developer'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('mcp.clients', 1)
            ->where('mcp.clients.0.name', 'Claude idle'));
});
