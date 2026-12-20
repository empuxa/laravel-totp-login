<?php

namespace Empuxa\TotpLogin\Support;

final class LoginCodeHash
{
    // Fixed-length input keeps the entire identifier and OTP within bcrypt's byte limit.
    public static function input(string $identifier, string $code): string
    {
        return hash_hmac('sha256', "totp-login\0" . strlen($identifier) . ':' . $identifier . $code, (string) config('app.key'));
    }
}
