<?php

use Empuxa\TotpLogin\Events\CodeExpired;
use Empuxa\TotpLogin\Events\IdentifierRateLimitContinued;
use Empuxa\TotpLogin\Events\IdentifierRateLimitExceeded;
use Empuxa\TotpLogin\Jobs\CreateAndSendLoginCode;
use Empuxa\TotpLogin\Notifications\LoginCode;
use Empuxa\TotpLogin\Requests\IdentifierRequest;
use Empuxa\TotpLogin\Support\LoginCodeHash;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

it('counts successful requests and preserves the code during cooldown', function () {
    Notification::fake();
    $user = createUser();
    $this->post(route('totp-login.identifier.handle'), ['email' => $user->email])->assertSessionHasNoErrors();
    $hash = $user->fresh()->login_totp_code;
    $this->post(route('totp-login.identifier.handle'), ['email' => $user->email])->assertSessionHasNoErrors();
    Notification::assertSentToTimes($user, LoginCode::class, 1);
    expect($user->fresh()->login_totp_code)->toBe($hash);
    $request = IdentifierRequest::create('/', 'POST', ['email' => $user->email]);
    expect(RateLimiter::attempts($request->throttleKey()))->toBe(2);
    $this->travel(31)->seconds();
    $this->post(route('totp-login.identifier.handle'), ['email' => $user->email])->assertSessionHasNoErrors();
    Notification::assertSentToTimes($user, LoginCode::class, 2);
});

it('limits requests from one IP across different accounts', function () {
    Notification::fake();
    config(['totp-login.identifier.max_attempts_per_ip' => 1]);
    $user = createUser();
    $this->post(route('totp-login.identifier.handle'), ['email' => 'unknown@example.com']);
    $this->post(route('totp-login.identifier.handle'), ['email' => $user->email])->assertSessionHasNoErrors();
    Notification::assertNothingSent();
});

it('releases the send reservation after notification failure', function () {
    $user = createUser();
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('mail unavailable'));
    expect(fn () => CreateAndSendLoginCode::dispatchSync($user))->toThrow(RuntimeException::class);
    Notification::fake();
    CreateAndSendLoginCode::dispatchSync($user);
    Notification::assertSentToTimes($user, LoginCode::class, 1);
});

it('shares cooldown between manual and automatic sends', function () {
    Notification::fake();
    $user = createUser();
    CreateAndSendLoginCode::dispatchSync($user);
    $user->login_totp_code_valid_until = now()->subMinute();
    $user->saveQuietly();
    CreateAndSendLoginCode::dispatchSync($user, '', true);
    Notification::assertSentToTimes($user, LoginCode::class, 1);
});

it('expires an undelivered replacement so automatic retry can send a usable code', function () {
    $user = createUser(['login_totp_code_valid_until' => now()->subMinute()]);
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('mail unavailable'));
    expect(fn () => CreateAndSendLoginCode::dispatchSync($user, '', true))
        ->toThrow(RuntimeException::class, 'mail unavailable');
    expect(now()->greaterThan($user->fresh()->login_totp_code_valid_until))->toBeTrue();

    Notification::fake();
    CreateAndSendLoginCode::dispatchSync($user, '', true);
    $notification = Notification::sent($user, LoginCode::class)->sole();
    $code = implode('', $notification->toMail($user->fresh())->viewData['code']);
    expect(Hash::check(LoginCodeHash::input($user->email, $code), $user->fresh()->login_totp_code))->toBeTrue();
    $this->withSession(['email' => $user->email])->post(route('totp-login.code.handle'), [
        'code' => str_split($code),
    ])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('preserves a newer code when an earlier notification fails', function () {
    $user = createUser();
    $newHash = Hash::make('654321');
    $newExpiry = now()->addMinutes(15)->startOfSecond();
    Notification::shouldReceive('send')->once()->andReturnUsing(function () use ($user, $newHash, $newExpiry) {
        // Simulate another writer completing before the first send reports failure.
        $user->newQuery()->whereKey($user->getKey())->update([
            'login_totp_code'             => $newHash,
            'login_totp_code_valid_until' => $newExpiry,
        ]);
        throw new RuntimeException('earlier send failed');
    });
    expect(fn () => CreateAndSendLoginCode::dispatchSync($user))->toThrow(RuntimeException::class, 'earlier send failed');
    expect($user->fresh()->login_totp_code)->toBe($newHash);
    expect((string) $user->fresh()->login_totp_code_valid_until)->toBe($newExpiry->toDateTimeString());
});

it('does not charge another account for requests from a blocked IP', function () {
    Notification::fake();
    config(['totp-login.identifier.max_attempts_per_ip' => 1, 'totp-login.identifier.max_attempts' => 1]);
    $user = createUser();
    $route = route('totp-login.identifier.handle');
    $this->post($route, ['email' => 'unknown@example.com']);
    $this->post($route, ['email' => $user->email])->assertSessionHasNoErrors();
    Notification::assertNothingSent();
    $request = IdentifierRequest::create('/', 'POST', ['email' => $user->email]);
    expect(RateLimiter::attempts($request->throttleKey()))->toBe(0);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.6'])->post($route, ['email' => $user->email]);
    Notification::assertSentToTimes($user, LoginCode::class, 1);
});

it('allows immediate login after logout without resetting the request budget', function () {
    Notification::fake();
    config(['totp-login.identifier.max_attempts' => 2]);
    $user = createUser();
    $route = route('totp-login.identifier.handle');
    foreach ([1, 2] as $count) {
        $this->post($route, ['email' => $user->email])->assertSessionHasNoErrors();
        Notification::assertSentToTimes($user, LoginCode::class, $count);
        $code = Notification::sent($user, LoginCode::class)->last()->toMail($user->fresh())->viewData['code'];
        $this->post(route('totp-login.code.handle'), ['code' => $code])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
        expect($user->fresh()->login_totp_code)->toBeNull();
        auth()->logout();
        session()->invalidate();
    }
    $this->post($route, ['email' => $user->email])->assertSessionHasNoErrors();
    Notification::assertSentToTimes($user, LoginCode::class, 2);
});

it('allows a different IP to request a code after cooldown despite repeated manual requests', function () {
    Notification::fake();
    $user = createUser();
    $route = route('totp-login.identifier.handle');
    for ($i = 0; $i < 6; $i++) {
        $this->post($route, ['email' => $user->email])->assertSessionHasNoErrors();
    }

    $this->travel(31)->seconds();
    $this->post($route, ['email' => $user->email]);
    Notification::assertSentToTimes($user, LoginCode::class, 1);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.3'])->post($route, ['email' => $user->email]);
    Notification::assertSentToTimes($user, LoginCode::class, 2);
});

it('limits actual issuances across IPs and preserves the latest usable code', function () {
    Notification::fake();
    config(['totp-login.identifier.max_sends_per_account' => 1]);
    $user = createUser(['login_totp_code_valid_until' => now()->subMinute()]);
    $this->withSession(['email' => $user->email])
        ->post(route('totp-login.code.handle'), ['code' => str_split('123456')])->assertSessionHasErrors('code');
    $hash = $user->fresh()->login_totp_code;

    $this->travel(31)->seconds();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.3'])
        ->post(route('totp-login.identifier.handle'), ['email' => $user->email])->assertSessionHasNoErrors();
    Notification::assertSentToTimes($user, LoginCode::class, 1);
    expect($user->fresh()->login_totp_code)->toBe($hash);
    $this->travel(30)->seconds();
    $this->post(route('totp-login.identifier.handle'), ['email' => $user->email]);
    Notification::assertSentToTimes($user, LoginCode::class, 2);
});

it('does not charge skipped replacements or emit identifier lockouts from the code form', function () {
    Notification::fake();
    Event::fake([CodeExpired::class, IdentifierRateLimitExceeded::class, IdentifierRateLimitContinued::class, Lockout::class]);
    config([
        'totp-login.identifier.max_attempts'          => 1,
        'totp-login.identifier.max_attempts_per_ip'   => 1,
        'totp-login.identifier.max_sends_per_account' => 2,
    ]);
    $user = createUser();
    CreateAndSendLoginCode::dispatchSync($user, '127.0.0.1', true);
    CreateAndSendLoginCode::dispatchSync($user);
    $user->login_totp_code_valid_until = now()->subMinute();
    $user->saveQuietly();

    for ($i = 0; $i < 5; $i++) {
        $this->withSession(['email' => $user->email])
            ->post(route('totp-login.code.handle'), ['code' => str_split('123456')])->assertSessionHasErrors('code');
    }
    Event::assertDispatchedTimes(CodeExpired::class, 5);
    Event::assertNotDispatched(IdentifierRateLimitExceeded::class);
    Event::assertNotDispatched(IdentifierRateLimitContinued::class);
    Event::assertNotDispatched(Lockout::class);
    Notification::assertSentToTimes($user, LoginCode::class, 1);

    $this->travel(31)->seconds();
    $this->post(route('totp-login.identifier.handle'), ['email' => $user->email]);
    Notification::assertSentToTimes($user, LoginCode::class, 2);
});

it('applies the shared IP ceiling to eligible replacements without identifier events', function () {
    Notification::fake();
    Event::fake([IdentifierRateLimitExceeded::class, Lockout::class]);
    config(['totp-login.identifier.max_attempts_per_ip' => 1]);
    $user = createUser(['login_totp_code_valid_until' => now()->subMinute()]);
    $this->post(route('totp-login.identifier.handle'), ['email' => 'missing@example.com']);
    $this->withSession(['email' => $user->email])
        ->post(route('totp-login.code.handle'), ['code' => str_split('123456')])->assertSessionHasErrors('code');
    Event::assertNotDispatched(IdentifierRateLimitExceeded::class);
    Event::assertNotDispatched(Lockout::class);
    Notification::assertNothingSent();
});
