<?php

use Empuxa\TotpLogin\Notifications\LoginCode;
use Empuxa\TotpLogin\Requests\CodeRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

it('shares the code attempt limit across inputs resolving to the same account', function () {
    config(['totp-login.code.max_attempts' => 1]);
    $user = createUser(['email' => 'jose@example.com']);

    // Simulate a resolver whose collation treats these spellings as equal.
    // This tests account limiting, not production-database row locking.
    $makeRequest = fn () => new class($user) extends CodeRequest
    {
        public function __construct(private Model $resolvedUser)
        {
            parent::__construct();
        }

        public function getUserModel(?string $identifier = null, bool $lock = false): ?Model
        {
            return $this->resolvedUser->fresh();
        }
    };

    session(['email' => 'jose@example.com']);
    $first = $makeRequest();
    $first->merge(['code' => str_split('999999')]);
    expect(fn () => $first->authenticate())->toThrow(ValidationException::class);
    $key = $first->throttleKey();

    session(['email' => 'josé@example.com']);
    $second = $makeRequest();
    $second->merge(['code' => str_split('123456')]);
    expect(fn () => $second->authenticate())->toThrow(ValidationException::class);
    expect($second->throttleKey())->toBe($key);
    expect(RateLimiter::attempts($key))->toBe(1);
    expect(now()->lessThan($user->fresh()->login_totp_code_valid_until))->toBeTrue();
});

it('counts failed code checks across accounts per IP', function () {
    config(['totp-login.code.max_attempts_per_ip' => 1]);
    $user = createUser();
    $this->withSession(['email' => 'missing@example.com'])
        ->post(route('totp-login.code.handle'), ['code' => str_split('999999')])
        ->assertSessionHasErrors('code');
    $this->withSession(['email' => $user->email])
        ->post(route('totp-login.code.handle'), ['code' => str_split('123456')])
        ->assertSessionHasErrors('code');
    $this->assertGuest();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.3'])
        ->post(route('totp-login.code.handle'), ['code' => str_split('123456')])
        ->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('supports 31 logins on one IP and preserves earlier failed checks', function () {
    Notification::fake();
    config(['hashing.bcrypt.rounds' => 4, 'totp-login.code.max_attempts_per_ip' => 2]);
    $route = route('totp-login.code.handle');
    $fail = fn () => $this->withSession(['email' => 'missing@example.com'])
        ->post($route, ['code' => str_split('999999')])->assertSessionHasErrors('code');
    $fail();
    for ($i = 1; $i <= 31; $i++) {
        $user = createUser(['email' => "user{$i}@example.com", 'login_totp_code' => null]);
        $this->post(route('totp-login.identifier.handle'), ['email' => $user->email]);
        $code = Notification::sent($user, LoginCode::class)->sole()->toMail($user->fresh())->viewData['code'];
        $this->post($route, ['code' => $code])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
        auth()->logout();
        session()->invalidate();
    }
    $fail();
    $user = createUser();
    $this->withSession(['email' => $user->email])->post($route, ['code' => str_split('123456')])
        ->assertSessionHasErrors('code');
    $this->assertGuest();
});

it('charges expired codes to the verification IP limit until its window ends', function () {
    Notification::fake();
    config(['totp-login.code.max_attempts_per_ip' => 1]);
    $expired = createUser(['email' => 'expired@example.com', 'login_totp_code_valid_until' => now()->subMinute()]);
    $other = createUser();
    $route = route('totp-login.code.handle');
    $this->withSession(['email' => $expired->email])->post($route, ['code' => str_split('123456')])
        ->assertSessionHasErrors('code');
    $this->withSession(['email' => $other->email])->post($route, ['code' => str_split('123456')])
        ->assertSessionHasErrors('code');
    $this->assertGuest();

    $this->travel(61)->seconds();
    $this->post($route, ['code' => str_split('123456')])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($other);
});
