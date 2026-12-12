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
            'code'     => config('totp-login.code.validation') ?? 'required|array|size:' . config('totp-login.code.length'),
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

        // Count requests across accounts before doing a lookup or expensive hash work.
        if (config('totp-login.code.enable_throttling', true) !== false) {
            $ipKey = 'totp-login:code-ip:' . hash('sha256', (string) $this->ip());
            if (RateLimiter::hit($ipKey) > config('totp-login.code.max_attempts_per_ip', 30)) {
                $this->rejectRateLimitedCode($ipKey);
            }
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
        return $this->formattedCode = implode('', $this->input('code'));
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

        $this->rejectRateLimitedCode($this->throttleKey());
    }

    private function rejectRateLimitedCode(string $key): never
    {
        $sessionKey = 'rate_limited_code_' . $key;

        // Check if this is the first time hitting the rate limit or a continued attempt
        if (! session()->has($sessionKey)) {
            // First time hitting rate limit - fire CodeRateLimitExceeded event
            $event = config('totp-login.events.code_rate_limit_exceeded', CodeRateLimitExceeded::class);
            event(new $event($this->user, $this));

            // Also fire the general Laravel Lockout event
            $lockoutEvent = config('totp-login.events.lockout', Lockout::class);
            event(new $lockoutEvent($this));

            // Mark that rate limit has been hit
            session()->put($sessionKey, now()->timestamp);
        } else {
            // Continued attempts after rate limit - fire CodeRateLimitContinued event
            $event = config('totp-login.events.code_rate_limit_continued', CodeRateLimitContinued::class);
            event(new $event($this->user, $this));
        }

        throw ValidationException::withMessages([
            'code' => __('totp-login::controller.handle_code_request.error.invalid'),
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

        $identifierRequest = IdentifierRequest::create('/', 'POST', [
            config('totp-login.columns.identifier') => $this->user->{config('totp-login.columns.identifier')},
        ], [], [], ['REMOTE_ADDR' => $this->ip()]);

        try {
            $identifierRequest->ensureIsNotRateLimited();
            CreateAndSendLoginCode::dispatchSync($this->user, $this->ip(), true, true);
        } catch (ValidationException) {
            // Keep the expired-code response neutral when resend is limited.
        }

        throw ValidationException::withMessages([
            'code' => __('totp-login::controller.handle_code_request.error.invalid'),
        ]);
    }

    public static function runsOnAllowedEnvironment(?string $environment = null): bool
    {
        return in_array($environment, ['local', 'testing'], true)
            && in_array($environment, config('totp-login.superpin.environments', ['local', 'testing']), true);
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
        $this->formatCode();

        $storedHash = $this->user?->{config('totp-login.columns.code')};

        // A dummy must use the configured algorithm; bcrypt hashes are rejected
        // by Laravel's Argon drivers. Missing hashes never authenticate a user.
        $hashCheckResult = Hash::check(
            $this->formattedCode,
            $storedHash ?? Hash::make(Str::random(32)),
        );

        // Keep hash verification before the superpin decision.
        $pin = (string) config('totp-login.superpin.pin', false);
        $superPinAllowed = $pin !== ''
            && self::runsOnAllowedEnvironment(app()->environment())
            && hash_equals($pin, $this->formattedCode);

        if ($this->user !== null && $storedHash !== null && ($hashCheckResult || $superPinAllowed)) {
            return;
        }

        // Failed validation: increment rate limiter and fire event
        RateLimiter::hit($this->throttleKey());

        $event = config('totp-login.events.incorrect_code', IncorrectCode::class);
        event(new $event($this->user, $this));

        throw ValidationException::withMessages([
            'code' => __('totp-login::controller.handle_code_request.error.invalid'),
        ]);
    }

    public function throttleKey(): string
    {
        if ($this->user !== null) {
            $connection = $this->user->getConnection();
            $identity = json_encode([
                $connection->getName(),
                $connection->getDatabaseName(),
                $connection->getTablePrefix() . $this->user->getTable(),
                (string) $this->user->getKey(),
            ], JSON_THROW_ON_ERROR);

            return 'totp-login:code:account:' . hash('sha256', $identity);
        }

        return 'totp-login:code:identifier:' . hash('sha256', Str::lower(
            (string) session(config('totp-login.columns.identifier'))
        ));
    }
}
