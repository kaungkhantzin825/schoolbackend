<?php

namespace App\Support;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sign-in sessions are Sanctum tokens. Two limits, both enforced here on the
 * server (a browser timer alone can be bypassed by anyone holding the token):
 *
 *  - lifetime: the token's own expires_at, set when it is issued.
 *  - idle:     checked on every request against last_used_at, through
 *              Sanctum::authenticateAccessTokensUsing() (AppServiceProvider).
 *              Sanctum runs that callback BEFORE it refreshes last_used_at, so
 *              the value seen here really is the previous request's time.
 */
class SessionTokens
{
    public static function idleMinutes(): int
    {
        return max(0, (int) config('acvr.session.idle_minutes', 30));
    }

    public static function lifetimeHours(): int
    {
        return max(1, (int) config('acvr.session.lifetime_hours', 12));
    }

    /**
     * Issue a token and describe its limits for the client's countdown.
     *
     * @return array{token: string, session: array}
     */
    public static function issue(User $user, string $name): array
    {
        $expiresAt = now()->addHours(self::lifetimeHours());
        $token = $user->createToken($name, ['*'], $expiresAt);

        return [
            'token' => $token->plainTextToken,
            'session' => self::describe($token->accessToken),
        ];
    }

    /** Limits of an existing token — what GET /session returns. */
    public static function describe(?PersonalAccessToken $token): array
    {
        $expiresAt = $token?->expires_at
            ?? $token?->created_at?->copy()->addHours(self::lifetimeHours());

        return [
            'idle_minutes' => self::idleMinutes(),
            'expires_at' => $expiresAt?->toIso8601String(),
            'server_time' => now()->toIso8601String(),
        ];
    }

    /** False once the token has gone unused for longer than the idle limit. */
    public static function isFresh(PersonalAccessToken $token): bool
    {
        $idle = self::idleMinutes();

        if ($idle === 0) {
            return true;
        }

        $lastSeen = $token->last_used_at ?? $token->created_at;

        return $lastSeen !== null && $lastSeen->gt(now()->subMinutes($idle));
    }
}
