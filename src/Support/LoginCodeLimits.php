<?php

namespace Empuxa\TotpLogin\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;

final class LoginCodeLimits
{
    public static function accountKey(Model $user): string
    {
        $connection = $user->getConnection();
        $identity = json_encode([
            $connection->getName(),
            $connection->getDatabaseName(),
            $connection->getTablePrefix() . $user->getTable(),
            (string) $user->getKey(),
        ], JSON_THROW_ON_ERROR);

        return hash('sha256', $identity);
    }

    /** Charge one request and return the blocking key if the IP has reached its limit. */
    public static function reserveRequest(string $ip): ?string
    {
        $key = 'totp-login:request-ip:' . hash('sha256', $ip);
        $limit = config('totp-login.identifier.max_attempts_per_ip', 60);

        return RateLimiter::tooManyAttempts($key, $limit) || RateLimiter::hit($key) > $limit
            ? $key
            : null;
    }
}
