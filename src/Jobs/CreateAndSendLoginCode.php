<?php

namespace Empuxa\TotpLogin\Jobs;

use Empuxa\TotpLogin\Support\LoginCodeDelivery;
use Empuxa\TotpLogin\Support\LoginCodeHash;
use Empuxa\TotpLogin\Support\LoginCodeLimits;
use Empuxa\TotpLogin\Support\LoginUsers;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

class CreateAndSendLoginCode
{
    use Dispatchable;
    use SerializesModels;

    private readonly string $identifier;

    private readonly mixed $userId;

    private bool $handled = false;

    public function __construct(
        public $user,
        public readonly string $ip = '',
        public readonly bool $onlyIfExpired = false,
        public readonly bool $reportDeliveryFailure = false,
    ) {
        $this->identifier = (string) $user->{config('totp-login.columns.identifier')};
        $this->userId = $user->getKey();
    }

    public static function forRequest($user, string $ip, bool $onlyIfExpired = false): void
    {
        $job = new self($user, $ip, $onlyIfExpired, true);
        $bus = app(Dispatcher::class);

        if (! config('totp-login.identifier.send_after_response', true)) {
            $bus->dispatchSync($job);

            return;
        }

        // Register the callback only after a successful commit, never on rollback.
        $connection = $user->getConnection();
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit(fn () => $bus->dispatchAfterResponse($job));

            return;
        }

        $bus->dispatchAfterResponse($job);
    }

    /**
     * Generates a random OTP code, hashes it, stores it in the database, and sends it to the user.
     * Synchronous unless deferred until an outer transaction commits; sends after storage commits.
     *
     * @throws \Exception
     */
    public function handle(): void
    {
        // A reused Laravel application can run the same termination callback again.
        if ($this->handled) {
            return;
        }
        $this->handled = true;

        $connection = $this->user->getConnection();

        // Laravel may invoke afterCommit immediately inside a test transaction.
        // Continue with issuance directly so the callback cannot register itself again.
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($this->sendAfterCommit(...));

            return;
        }

        $this->sendAfterCommit();
    }

    private function sendAfterCommit(): void
    {
        $key = 'totp-login:send:' . hash('sha256', Str::lower($this->identifier));
        $throttled = config('totp-login.identifier.enable_throttling', true) !== false;
        $lock = $throttled ? Cache::lock($key . ':lock', 120) : null;

        if ($lock && ! $lock->get()) {
            return;
        }

        try {
            $this->issueAndDeliver($throttled ? $key : null);
        } finally {
            $lock?->release();
        }
    }

    private function issueAndDeliver(?string $cooldownKey): void
    {
        $result = $this->user->getConnection()->transaction(function () use ($cooldownKey): ?array {
            $columns = config('totp-login.columns');
            $query = LoginUsers::query($this->user)->whereKey($this->userId);
            $query->lockForUpdate();
            $user = $query->first();

            if ($user === null || (string) $user->{$columns['identifier']} !== $this->identifier) {
                return null;
            }

            // Tie the cooldown to this issuance. A consumed code has no hash,
            // even if a slow delivery finishes after verification.
            $currentHash = $user->getRawOriginal($columns['code']);
            if ($cooldownKey !== null && $currentHash !== null
                && Cache::get($cooldownKey) === hash('sha256', $currentHash)) {
                return null;
            }

            if ($this->onlyIfExpired && now() < $user->{$columns['code_valid_until']}) {
                return null;
            }

            // Serialize the per-account check and charge under the same row lock.
            $accountKey = null;
            if ($cooldownKey !== null) {
                $accountKey = 'totp-login:issuance:' . LoginCodeLimits::accountKey($user);
                if (RateLimiter::tooManyAttempts($accountKey, config('totp-login.identifier.max_sends_per_account', 10))) {
                    return null;
                }

                // Manual requests already reserved their IP slot in IdentifierRequest.
                if ($this->onlyIfExpired && LoginCodeLimits::reserveRequest($this->ip) !== null) {
                    return null;
                }
            }

            $code = self::createCode();
            $user->{$columns['code']} = Hash::make(LoginCodeHash::input($this->identifier, $code));
            $user->{$columns['code_valid_until']} = now()->addSeconds(config('totp-login.code.expires_in'));
            $user->saveQuietly();
            if ($accountKey !== null) {
                RateLimiter::hit($accountKey);
            }

            foreach ([$columns['code'], $columns['code_valid_until']] as $column) {
                $this->user->setAttribute($column, $user->getAttribute($column));
                $this->user->syncOriginalAttribute($column);
            }

            return [$user, $code];
        });

        if ($result !== null) {
            [$user, $code] = $result;

            $notification = config('totp-login.notification');
            $columns = config('totp-login.columns');

            $issuedHash = $user->getRawOriginal($columns['code']);
            $issuedId = $user->getKey();

            try {
                $sent = app(LoginCodeDelivery::class)->send($user->notify(...), new $notification($code, $this->ip));
            } catch (Throwable $exception) {
                $sent = false;
            }

            if (! $sent) {
                // Compare and expire in one update: never invalidate a newer
                // code that another writer stored while this send was pending.
                $expiredAt = now()->subMinute();
                $updated = $user->newQuery()->whereKey($issuedId)
                    ->where($columns['code'], $issuedHash)
                    ->update([$columns['code_valid_until'] => $expiredAt]);

                if ($updated > 0) {
                    $this->user->{$columns['code_valid_until']} = $expiredAt;
                    $this->user->syncOriginalAttribute($columns['code_valid_until']);
                }

                if (! isset($exception)) {
                    return;
                }

                if ($this->reportDeliveryFailure) {
                    report($exception);

                    return;
                }

                throw $exception;
            }

            if ($cooldownKey !== null) {
                Cache::put($cooldownKey, hash('sha256', $issuedHash), max(1, (int) config('totp-login.identifier.resend_cooldown', 30)));
            }
        }
    }

    /**
     * @throws \Exception
     */
    public static function createCode(): string
    {
        return str_pad(
            (string) random_int(0, (int) str_repeat('9', config('totp-login.code.length'))),
            config('totp-login.code.length'),
            '0',
            STR_PAD_LEFT,
        );
    }
}
