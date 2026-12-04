<?php

declare(strict_types=1);

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/**
 * Signs a user out everywhere: their browser sessions (database session
 * driver) and every Passport access and refresh token, personal tokens
 * included. Used after a password reset or change and when a client
 * contact's access is revoked.
 */
final class RevokeUserAccess
{
    /**
     * @param  string|null  $exceptSessionId  Session to keep (the caller's own).
     */
    public static function for(User $user, ?string $exceptSessionId = null): void
    {
        self::sessions($user, $exceptSessionId);
        self::tokens($user);
    }

    public static function sessions(User $user, ?string $exceptSessionId = null): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::connection(config('session.connection'))
            ->table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($exceptSessionId !== null, fn ($q) => $q->where('id', '!=', $exceptSessionId))
            ->delete();
    }

    public static function tokens(User $user): void
    {
        $tokens = Passport::token()->newQuery()->where('user_id', $user->getKey());

        DB::table('oauth_refresh_tokens')
            ->whereIn('access_token_id', (clone $tokens)->select('id'))
            ->update(['revoked' => true]);

        $tokens->update(['revoked' => true]);
    }
}
