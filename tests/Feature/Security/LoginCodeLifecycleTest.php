<?php

use Empuxa\TotpLogin\Events\CodeRateLimitContinued;
use Empuxa\TotpLogin\Events\CodeRateLimitExceeded;
use Empuxa\TotpLogin\Events\IdentifierRateLimitContinued;
use Empuxa\TotpLogin\Events\IdentifierRateLimitExceeded;
use Empuxa\TotpLogin\Jobs\CreateAndSendLoginCode;
use Empuxa\TotpLogin\Models\User;
use Empuxa\TotpLogin\Notifications\LoginCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

class VerifiedLoginUser extends User
{
    protected $table = 'users';

    public static function totpLoginScope(): Builder
    {
        return self::whereNotNull('email_verified_at');
    }
}

it('rejects a code after a bulk identifier change', function () {
    Notification::fake();
    $user = createUser();
    CreateAndSendLoginCode::dispatchSync($user);
    $code = Notification::sent($user, LoginCode::class)->sole()->toMail($user)->viewData['code'];
    $user->newQuery()->whereKey($user)->update(['email' => 'changed@example.com']);
    $this->withSession(['email' => 'changed@example.com'])->post(route('totp-login.code.handle'), [
        'code' => $code,
    ])->assertSessionHasErrors('code');
    $this->assertGuest();
});

it('rejects unbound codes from older versions', function () {
    $user = createUser(['login_totp_code' => Hash::make('123456')]);
    $this->withSession(['email' => $user->email])->post(route('totp-login.code.handle'), [
        'code' => str_split('123456'),
    ])->assertSessionHasErrors('code');
    $this->assertGuest();
});

it('rechecks eligibility and the original recipient after commit', function (array $changes) {
    Notification::fake();
    config(['totp-login.model' => VerifiedLoginUser::class]);
    $user = createUser();
    $before = $user->login_totp_code;
    $user->getConnection()->transaction(function () use ($user, $changes) {
        CreateAndSendLoginCode::dispatchSync($user);
        $user->update($changes);
    });
    Notification::assertNothingSent();
    expect($user->fresh()->login_totp_code)->toBe($before);
})->with([
    'scope revoked'     => [['email_verified_at' => null]],
    'recipient changed' => [['email' => 'changed@example.com']],
]);

it('preserves pending model edits and syncs just the issued code fields', function () {
    Notification::fake();
    $user = createUser();
    $user->name = 'Unpublished';
    CreateAndSendLoginCode::dispatchSync($user);
    expect($user->getDirty())->toBe(['name' => 'Unpublished'])
        ->and($user->fresh()->name)->toBe('Test User')
        ->and($user->login_totp_code)->toBe($user->fresh()->login_totp_code);
});

it('keeps codes out of old input while preserving validation feedback', function (string $code, string $remember, string $field) {
    $user = createUser();
    $this->withSession(['email' => $user->email])->post(route('totp-login.code.handle'), [
        'code'     => str_split($code),
        'remember' => $remember,
    ])->assertSessionHasErrors($field)->assertSessionMissing('_old_input.code')
        ->assertSessionHas('_old_input.remember', $remember);
    $this->assertGuest();
})->with([
    ['123456', 'invalid', 'remember'],
    ['123', 'true', 'code'],
    ['999999', 'false', 'code'],
]);

it('keeps JSON validation responses intact', function () {
    $this->postJson(route('totp-login.code.handle'), ['code' => ['1']])
        ->assertUnprocessable()->assertJsonValidationErrors('code')->assertSessionMissing('_old_input.code');
});

it('expires a suppressed delivery and permits immediate retry', function (string $event) {
    $user = createUser();
    Event::listen($event, static fn () => false);
    CreateAndSendLoginCode::dispatchSync($user);
    expect(now()->greaterThan($user->fresh()->login_totp_code_valid_until))->toBeTrue();
    Notification::fake();
    CreateAndSendLoginCode::dispatchSync($user, '', true);
    Notification::assertSentToTimes($user, LoginCode::class, 1);
})->with([NotificationSending::class, MessageSending::class]);

it('keeps a code active when the synchronous mail channel accepts it', function () {
    $user = createUser();
    CreateAndSendLoginCode::dispatchSync($user);
    expect(now()->lessThan($user->fresh()->login_totp_code_valid_until))->toBeTrue();
});

it('starts a new verification lockout after the previous window', function () {
    Event::fake([CodeRateLimitExceeded::class, CodeRateLimitContinued::class]);
    config(['totp-login.code.max_attempts' => 1]);
    $user = createUser();
    $this->withSession(['email' => $user->email]);
    foreach ([1, 2] as $window) {
        for ($i = 0; $i < 3; $i++) {
            $this->post(route('totp-login.code.handle'), ['code' => str_split('999999')])
                ->assertSessionHasErrors('code')->assertSessionMissing('_old_input.code');
        }
        Event::assertDispatchedTimes(CodeRateLimitExceeded::class, $window);
        Event::assertDispatchedTimes(CodeRateLimitContinued::class, $window);
        $this->travel(61)->seconds();
    }
});

it('starts a new identifier lockout after the previous window', function () {
    Event::fake([IdentifierRateLimitExceeded::class, IdentifierRateLimitContinued::class]);
    config(['totp-login.identifier.max_attempts' => 1]);
    foreach ([1, 2] as $window) {
        for ($i = 0; $i < 3; $i++) {
            $this->post(route('totp-login.identifier.handle'), ['email' => 'missing@example.com']);
        }
        Event::assertDispatchedTimes(IdentifierRateLimitExceeded::class, $window);
        Event::assertDispatchedTimes(IdentifierRateLimitContinued::class, $window);
        $this->travel(61)->seconds();
    }
});

it('defers initial and replacement messages by default', function () {
    Bus::fake([CreateAndSendLoginCode::class]);
    $user = createUser(['login_totp_code_valid_until' => now()->subMinute()]);
    $this->post(route('totp-login.identifier.handle'), ['email' => $user->email]);
    Bus::assertDispatchedAfterResponse(CreateAndSendLoginCode::class, fn ($job) => ! $job->onlyIfExpired);
    $this->post(route('totp-login.code.handle'), ['code' => str_split('123456')])->assertSessionHasErrors('code');
    Bus::assertDispatchedAfterResponse(CreateAndSendLoginCode::class, fn ($job) => $job->onlyIfExpired);
});

it('can explicitly send messages synchronously', function () {
    Bus::fake([CreateAndSendLoginCode::class]);
    config(['totp-login.identifier.send_after_response' => false]);
    $this->post(route('totp-login.identifier.handle'), ['email' => createUser()->email]);
    Bus::assertDispatchedSync(CreateAndSendLoginCode::class);
    Bus::assertNotDispatchedAfterResponse(CreateAndSendLoginCode::class);
});

it('does not schedule deferred mail for rolled back changes', function () {
    Bus::fake([CreateAndSendLoginCode::class]);
    config(['totp-login.identifier.send_after_response' => true]);
    $user = createUser();
    $connection = $user->getConnection();
    $connection->beginTransaction();
    try {
        CreateAndSendLoginCode::forRequest($user, '');
    } finally {
        $connection->rollBack();
    }
    Bus::assertNotDispatchedAfterResponse(CreateAndSendLoginCode::class);
});

class SelectiveLoginNotification extends LoginCode
{
    public function via(mixed $notifiable): array
    {
        return ['mail', AcceptedLoginChannel::class];
    }

    public function shouldSend($notifiable, $channel): bool
    {
        return $channel !== 'mail' && $notifiable->email_verified_at !== null;
    }
}

class AcceptedLoginChannel
{
    public function send($notifiable, $notification): void {}
}

it('keeps a code only if at least one synchronous channel accepted it', function (bool $eligible) {
    config(['totp-login.notification' => SelectiveLoginNotification::class]);
    $user = createUser(['email_verified_at' => $eligible ? now() : null]);
    CreateAndSendLoginCode::dispatchSync($user);
    expect(now()->lessThan($user->fresh()->login_totp_code_valid_until))->toBe($eligible);
})->with([true, false]);

it('runs a deferred issuance only once across repeated HTTP termination', function () {
    Notification::fake();
    $user = createUser();
    $this->post(route('totp-login.identifier.handle'), ['email' => $user->email]);
    $this->travel(31)->seconds();
    $this->get(route('totp-login.code.form'))->assertOk();
    Notification::assertSentToTimes($user, LoginCode::class, 1);
});
