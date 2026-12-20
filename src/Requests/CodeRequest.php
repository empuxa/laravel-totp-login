<?php

namespace Empuxa\TotpLogin\Requests;

use Empuxa\TotpLogin\Events\CodeExpired;
use Empuxa\TotpLogin\Events\CodeRateLimitContinued;
use Empuxa\TotpLogin\Events\CodeRateLimitExceeded;
use Empuxa\TotpLogin\Events\IncorrectCode;
use Empuxa\TotpLogin\Events\InvalidCodeFormat;
use Empuxa\TotpLogin\Events\MissingCodeData;
use Empuxa\TotpLogin\Events\MissingSessionInformation;
use Empuxa\TotpLogin\Exceptions\MissingCode as MissingCodeException;
use Empuxa\TotpLogin\Exceptions\MissingSessionInformation as MissingSessionInformationException;
use Empuxa\TotpLogin\Jobs\CreateAndSendLoginCode;
use Empuxa\TotpLogin\Jobs\ResetLoginCode;
use Empuxa\TotpLogin\Support\LoginCodeHash;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CodeRequest extends BaseRequest
{
    /**
     * @var Model|null
     */
    public $user;

    public ?string $formattedCode = '';

    public function rules(): array
    {
        return [
            'code'     => config('totp-login.code.validation'),
            'code.*'   => 'required|numeric|digits:1',
            'remember' => [
                'sometimes',
                // Boolean doesn't work here since it's a fake input
                Rule::in(['true', 'false']),
            ],
        ];
    }

    /**
     * @throws ValidationException
     */
    protected function failedValidation(Validator $validator): void
    {
        $event = config('totp-login.events.invalid_code_format', InvalidCodeFormat::class);
        event(new $event(null, $this));

        parent::failedValidation($validator);
    }

    /**
     * @throws ValidationException
     * @throws \Throwable
     */
    public function authenticate(): void
    {
        if (! session(config('totp-login.columns.identifier'))) {
            $event = config('totp-login.events.missing_session_information', MissingSessionInformation::class);
            event(new $event(null, $this));

            throw new MissingSessionInformationException;
        }

        if (! is_array($this->input('code'))) {
            $event = config('totp-login.events.missing_code_data', MissingCodeData::class);
            event(new $event(null, $this));

            throw new MissingCodeException;
        }

        // Validate and consume under the same row lock on the model's connection.
        $connection = (new (config('totp-login.model')))->getConnection();
        $result = $connection->transaction(function (): bool|ValidationException {
            $this->user = $this->getUserModel(session(config('totp-login.columns.identifier')), true);

            $this->ensureIsNotRateLimited();

            if ($this->user !== null && now() >= $this->user->{config('totp-login.columns.code_valid_until')}) {
                return true;
            }

            try {
                $this->validateCode();
            } catch (ValidationException $failure) {
                // Commit the failed attempt before throwing. The database cache
                // may use the same connection as the locked user row.
                return $failure;
            }

            ResetLoginCode::dispatchSync($this->user);

            return false;
        });

        if ($result instanceof ValidationException) {
            throw $result;
        }

        if ($result) {
            $this->ensureCodeIsNotExpired();
        }

        RateLimiter::clear($this->throttleKey());

        session()->forget('rate_limited_code_' . $this->throttleKey());
    }

    public function formatCode(): string
    {
        collect($this->input('code'))->each(function ($digit): void {
            $this->formattedCode .= $digit;
        });

        return $this->formattedCode;
    }

    /**
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (config('totp-login.code.enable_throttling', true) === false) {
            return;
        }

        if (! RateLimiter::tooManyAttempts($this->throttleKey(), config('totp-login.code.max_attempts'))) {
            return;
        }

        $sessionKey = 'rate_limited_code_' . $this->throttleKey();

        if ($this->firstLockout($sessionKey, $this->throttleKey())) {
            // First time hitting rate limit - fire CodeRateLimitExceeded event
            $event = config('totp-login.events.code_rate_limit_exceeded', CodeRateLimitExceeded::class);
            event(new $event($this->user, $this));

            // Also fire the general Laravel Lockout event
            $lockoutEvent = config('totp-login.events.lockout', Lockout::class);
            event(new $lockoutEvent($this));
        } else {
            // Continued attempts after rate limit - fire CodeRateLimitContinued event
            $event = config('totp-login.events.code_rate_limit_continued', CodeRateLimitContinued::class);
            event(new $event($this->user, $this));
        }

        throw ValidationException::withMessages([
            // SECURITY NOTE: Displaying 'seconds' could help attackers time their attempts.
            // We expose it by default for better UX, but you can easily hide this information
            // by customizing the translation to show a generic message instead.
            'code' => __('totp-login::controller.handle_code_request.error.rate_limit', [
                'seconds' => RateLimiter::availableIn($this->throttleKey()),
            ]),
        ]);
    }

    /**
     * @throws ValidationException
     */
    public function ensureCodeIsNotExpired(): void
    {
        if (now() < $this->user->{config('totp-login.columns.code_valid_until')}) {
            return;
        }

        $event = config('totp-login.events.code_expired', CodeExpired::class);
        event(new $event($this->user, $this));

        // Send a new PIN for better UX.
        // SECURITY NOTE: This convenience feature could be abused for spam. Consider adding
        // additional rate limiting if you notice abuse patterns in your logs.
        CreateAndSendLoginCode::forRequest($this->user, (string) $this->ip(), true);

        throw ValidationException::withMessages([
            'code' => __('totp-login::controller.handle_code_request.error.expired'),
        ]);
    }

    /**
     * Checks if the superpin feature is allowed in the current environment.
     * Superpin provides a universal code for testing/development that bypasses normal validation.
     * The identifier exception below is evaluated separately in v7.
     */
    public static function runsOnAllowedEnvironment(?string $environment = null): bool
    {
        return filled($environment)
               && ! self::isProductionEnvironment($environment)
               && in_array($environment, config('totp-login.superpin.environments', ['local', 'testing']), true);
    }

    private static function isProductionEnvironment(string $environment): bool
    {
        return in_array(strtolower(trim($environment)), ['production', 'prod'], true);
    }

    /**
     * Identifier exceptions apply only outside production.
     * Useful for allowing specific test accounts to use superpin even in staging environments.
     * Configure via 'totp-login.superpin.bypassing_identifiers' config array.
     */
    public static function bypassesRestrictions(?string $identifier = null): bool
    {
        return ! self::isProductionEnvironment(app()->environment())
               && filled($identifier)
               && in_array($identifier, config('totp-login.superpin.bypassing_identifiers', []), true);
    }

    /**
     * Verify the hash before considering a superpin. A missing stored hash uses
     * a dummy with the configured algorithm. This is not a constant-time response
     * guarantee: missing hashes, expiry handling and notification delivery differ.
     *
     * @throws ValidationException
     */
    public function validateCode(): void
    {
        $this->formattedCode = '';
        $this->formatCode();

        $storedHash = $this->user?->{config('totp-login.columns.code')};

        // A dummy must use the configured algorithm; bcrypt hashes are rejected
        // by Laravel's Argon drivers. Missing hashes never authenticate a user.
        $hashCheckResult = Hash::check(
            LoginCodeHash::input((string) $this->user?->{config('totp-login.columns.identifier')}, $this->formattedCode),
            $storedHash ?? Hash::make(Str::random(32)),
        );

        // Keep hash verification before the superpin decision.
        $pin = (string) config('totp-login.superpin.pin', false);
        $superPinAllowed = $pin !== ''
            && hash_equals($pin, $this->formattedCode)
            && (self::runsOnAllowedEnvironment(app()->environment())
                || self::bypassesRestrictions($this->user?->{config('totp-login.columns.identifier')}));

        // Validation succeeds if either hash matches or superpin is valid
        if ($this->user !== null && (($storedHash !== null && $hashCheckResult) || $superPinAllowed)) {
            return;
        }

        // Failed validation: increment rate limiter and fire event
        RateLimiter::hit($this->throttleKey());

        $event = config('totp-login.events.incorrect_code', IncorrectCode::class);
        event(new $event($this->user, $this));

        // SECURITY NOTE: Displaying 'attempts_left' could help attackers optimize their strategy.
        // We expose it by default for better UX, but you can easily hide this information
        // by customizing the translation to show a generic message instead.
        throw ValidationException::withMessages([
            'code' => __('totp-login::controller.handle_code_request.error.wrong_totp', [
                'attempts_left' => config('totp-login.code.max_attempts') - RateLimiter::attempts(
                    $this->throttleKey(),
                ),
            ]),
        ]);
    }

    public function throttleKey(): string
    {
        // Throttle key uses only the identifier (no IP) since the user is already identified.
        // This prevents legitimate users from being locked out if their IP changes.
        return Str::lower($this->user?->{config('totp-login.columns.identifier')} ?? session(config('totp-login.columns.identifier')));
    }
}
