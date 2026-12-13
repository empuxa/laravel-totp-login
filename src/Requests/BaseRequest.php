<?php

namespace Empuxa\TotpLogin\Requests;

use Empuxa\TotpLogin\Support\LoginUsers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\RateLimiter;

class BaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @phpstan-ignore method.notFound */
        return auth()->guest();
    }

    public function getAuthenticatedUser(): ?Model
    {
        return $this->user ?? null;
    }

    public function getUserModel(?string $identifier = null, bool $lock = false): ?Model
    {
        $query = LoginUsers::query(new (config('totp-login.model')))->where(
            config('totp-login.columns.identifier'),
            $identifier ?? $this->input(config('totp-login.columns.identifier')),
        );

        // Apply pessimistic locking when requested (typically during code validation).
        // Use $lock=true when you need to prevent race conditions - this ensures only ONE
        // database transaction can read/modify this user record at a time.
        // IMPORTANT: Only use during code validation, NOT during identifier lookup.
        if ($lock) {
            $query = $query->lockForUpdate();
        }

        return $query->first();
    }

    protected function firstLockout(string $sessionKey, string $key): bool
    {
        $until = now()->timestamp + RateLimiter::availableIn($key);
        if (session()->get($sessionKey) === $until) {
            return false;
        }

        session()->put($sessionKey, $until);

        return true;
    }
}
