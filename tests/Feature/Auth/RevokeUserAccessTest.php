<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Passport\PersonalTokens;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function () {
    usePassportTestKeys();
});

/** Seeds a session row as if the user were signed in on another device. */
function seedSession(User $user, string $id): void
{
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $user->id,
        'ip_address' => '10.0.0.1',
        'user_agent' => 'test',
        'payload' => base64_encode(serialize([])),
        'last_activity' => time(),
    ]);
}

/** Issues a personal token plus a refresh token hanging off it. */
function seedTokens(User $user): string
{
    app(PersonalTokens::class)->ensureClient();
    $tokenId = (string) $user->createToken('herdr', ['mcp'])->getToken()->getKey();

    DB::table('oauth_refresh_tokens')->insert([
        'id' => Str::random(80),
        'access_token_id' => $tokenId,
        'revoked' => false,
        'expires_at' => now()->addMonth(),
    ]);

    return $tokenId;
}

function liveTokens(User $user): int
{
    return DB::table('oauth_access_tokens')->where('user_id', $user->id)->where('revoked', false)->count();
}

function liveRefreshTokens(string $accessTokenId): int
{
    return DB::table('oauth_refresh_tokens')->where('access_token_id', $accessTokenId)->where('revoked', false)->count();
}

it('signs out other sessions and revokes tokens on password change, keeping the current session', function () {
    config(['session.driver' => 'database']);

    $user = User::factory()->create();
    $other = User::factory()->create();
    seedSession($user, 'other-device-session-id-000000000000000');
    seedSession($other, 'someone-elses-session-id-0000000000000');
    $tokenId = seedTokens($user);

    $this->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('security.edit'));

    $current = session()->getId();

    // AuthenticateSession must not sign out the browser that made the change.
    $this->get(route('profile.edit'))->assertOk();

    expect(DB::table('sessions')->where('id', 'other-device-session-id-000000000000000')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'someone-elses-session-id-0000000000000')->exists())->toBeTrue()
        ->and(DB::table('sessions')->where('id', $current)->value('user_id'))->toBe($user->id)
        ->and(liveTokens($user))->toBe(0)
        ->and(liveRefreshTokens($tokenId))->toBe(0);
});

it('signs out every session and revokes tokens on password reset', function () {
    config(['session.driver' => 'database']);
    Notification::fake();

    $user = User::factory()->create();
    seedSession($user, 'other-device-session-id-000000000000000');
    $tokenId = seedTokens($user);

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors();

        return true;
    });

    expect(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(liveTokens($user))->toBe(0)
        ->and(liveRefreshTokens($tokenId))->toBe(0);
});

it('logs out a session whose password hash is stale', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('profile.edit'))->assertOk();

    $user->forceFill(['password' => 'changed-elsewhere'])->save();

    $this->get(route('profile.edit'))->assertRedirect(route('login'));
});
