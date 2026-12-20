<?php

use Empuxa\TotpLogin\Notifications\LoginCode;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

it('cannot log in with wrong code', function () {
    Notification::fake();

    $user = createUser();

    $response = $this
        ->withSession([
            config('totp-login.columns.identifier')       => $user->{config('totp-login.columns.identifier')},
            config('totp-login.columns.code_valid_until') => now()->addMinutes(10),
        ])
        ->post(route('totp-login.code.handle'), [
            'code' => [9, 9, 9, 9, 9, 9],
        ]);

    $response->assertStatus(302);

    $response->assertSessionHasErrors('code', __('controllers/session.store.error.totp_wrong', [
        'attempts_left' => config('totp-login.code.max_attempts') - 1,
    ]));

    expect(Auth::check())->toBeFalse();

    Notification::assertNothingSent();
});

it('cannot log in with expired session', function () {
    Notification::fake();

    $user = createUser([
        config('totp-login.columns.code_valid_until') => now()->subSecond(),
    ]);

    $response = $this
        ->withSession([
            config('totp-login.columns.identifier') => $user->{config('totp-login.columns.identifier')},
        ])
        ->post(route('totp-login.code.handle'), [
            'code' => [1, 2, 3, 4, 5, 6],
        ]);

    $response->assertStatus(302);

    $response->assertSessionHasErrors('code', __('controllers/session.store.error.expired'));

    expect(Auth::check())->toBeFalse();

    Notification::assertSentTo($user, LoginCode::class);
});

it('cannot login with rate limit', function () {
    Notification::fake();

    Config::set('totp-login.code.enable_throttling', true);

    $user = createUser([
        config('totp-login.columns.code_valid_until') => now()->addMinutes(10),
    ]);

    $session = [
        config('totp-login.columns.identifier') => $user->{config('totp-login.columns.identifier')},
    ];

    for ($i = 0; $i < config('totp-login.code.max_attempts'); $i++) {
        $this
            ->withSession($session)
            ->post(route('totp-login.code.handle'), [
                'code' => [9, 9, 9, 9, 9, 9],
            ]);
    }

    $response = $this
        ->withSession($session)
        ->post(route('totp-login.code.handle'), [
            'code' => [1, 2, 3, 4, 5, 6],
        ]);

    $response->assertStatus(302);

    $response->assertSessionHasErrors('code', __('controllers/session.store.error.rate_limit', [
        'seconds' => RateLimiter::availableIn($user->{config('totp-login.columns.identifier')}),
    ]));

    expect(Auth::check())->toBeFalse();

    Notification::assertNothingSent();
});

function loginWithCode(array $code): void
{
    $formattedCode = '';

    collect($code)->each(function ($digit) use (&$formattedCode): void {
        $formattedCode .= $digit;
    });

    $user = createUser([
        config('totp-login.columns.identifier')       => $formattedCode . '@example.com',
        config('totp-login.columns.code_valid_until') => now()->addMinutes(10),
    ], $formattedCode);

    $response = test()
        ->withSession([
            config('totp-login.columns.identifier') => $user->{config('totp-login.columns.identifier')},
        ])
        ->post(route('totp-login.code.handle'), [
            'code' => $code,
        ]);

    $response->assertStatus(302);

    $response->assertSessionHasNoErrors();

    $response->assertRedirect(config('totp-login.redirect'));

    expect(Auth::user()->id)->toBe($user->id);
}

it('can log in with correct code', function () {
    Notification::fake();

    $codes = [
        [1, 2, 3, 4, 5, 6],
        [9, 8, 7, 6, 5, 4],
    ];

    foreach ($codes as $code) {
        loginWithCode($code);
        Auth::logout();
    }
});

it('can log in through disabled rate limit', function () {
    Notification::fake();

    Config::set('totp-login.code.enable_throttling', false);

    $user = createUser([
        config('totp-login.columns.code_valid_until') => now()->addMinutes(10),
    ]);

    $session = [
        config('totp-login.columns.identifier') => $user->{config('totp-login.columns.identifier')},
    ];

    for ($i = 0; $i < config('totp-login.code.max_attempts'); $i++) {
        $this
            ->withSession($session)
            ->post(route('totp-login.code.handle'), [
                'code' => [9, 9, 9, 9, 9, 9],
            ]);
    }

    $response = $this
        ->withSession($session)
        ->post(route('totp-login.code.handle'), [
            'code' => [1, 2, 3, 4, 5, 6],
        ]);

    $response->assertStatus(302);

    $response->assertSessionHasNoErrors();

    $response->assertRedirect(config('totp-login.redirect'));

    expect(Auth::user()->id)->toBe($user->id);

    Notification::assertNothingSent();
});

it('can log in with superpin', function () {
    Notification::fake();

    Config::set('totp-login.superpin.pin', 333333);

    $user = createUser([
        config('totp-login.columns.code_valid_until') => now()->addMinutes(10),
    ]);

    $response = $this
        ->withSession([
            config('totp-login.columns.identifier') => $user->{config('totp-login.columns.identifier')},
        ])
        ->post(route('totp-login.code.handle'), [
            'code' => [3, 3, 3, 3, 3, 3],
        ]);

    $response->assertSessionHasNoErrors();

    $response->assertRedirect(config('totp-login.redirect'));

    expect(Auth::user()->id)->toBe($user->id);

    Notification::assertNothingSent();
});

it('cannot log in with superpin on wrong environment', function () {
    Notification::fake();

    Config::set('totp-login.superpin.pin', 333333);
    Config::set('totp-login.superpin.environments', ['production']);

    $user = createUser([
        config('totp-login.columns.code_valid_until') => now()->addMinutes(10),
    ]);

    $response = $this
        ->withSession([
            config('totp-login.columns.identifier') => $user->{config('totp-login.columns.identifier')},
        ])
        ->post(route('totp-login.code.handle'), [
            'code' => [3, 3, 3, 3, 3, 3],
        ]);

    $response->assertRedirect();

    $response->assertSessionHasErrors('code', __('controllers/session.store.error.totp_wrong', [
        'attempts_left' => config('totp-login.code.max_attempts') - 1,
    ]));

    expect(Auth::check())->toBeFalse();

    Notification::assertNothingSent();
});

it('can log in with superpin on wrong environment with bypassing identifier', function () {
    Notification::fake();

    Config::set('totp-login.superpin.pin', 333333);
    Config::set('totp-login.superpin.environments', ['production']);
    Config::set('totp-login.superpin.bypassing_identifiers', ['test@example.com']);

    $user = createUser([
        config('totp-login.columns.identifier')       => 'test@example.com',
        config('totp-login.columns.code_valid_until') => now()->addMinutes(10),
    ]);

    $response = $this
        ->withSession([
            config('totp-login.columns.identifier') => $user->{config('totp-login.columns.identifier')},
        ])
        ->post(route('totp-login.code.handle'), [
            'code' => [3, 3, 3, 3, 3, 3],
        ]);

    $response->assertSessionHasNoErrors();

    $response->assertRedirect(config('totp-login.redirect'));

    expect(Auth::user()->id)->toBe($user->id);

    Notification::assertNothingSent();
});

it('limits production superpin access to explicit account exceptions', function (string $environment, array $identifiers, bool $allowed) {
    $user = createUser(['email' => 'review@example.com']);
    config([
        'totp-login.superpin.pin'                   => '333333',
        'totp-login.superpin.environments'          => $allowed ? ['local', 'testing'] : [$environment],
        'totp-login.superpin.bypassing_identifiers' => $identifiers,
    ]);
    $this->withSession(['email' => $user->email]);
    $this->withHeader('X-CSRF-TOKEN', session()->token());
    $originalEnvironment = $this->app['env'];
    $this->app['env'] = $environment;
    try {
        $response = $this->post(route('totp-login.code.handle'), ['code' => str_split('333333')]);
        if ($allowed) {
            $response->assertSessionHasNoErrors();
        } else {
            $response->assertSessionHasErrors('code');
            $this->assertGuest();
            $this->post(route('totp-login.code.handle'), ['code' => str_split('123456')])->assertSessionHasNoErrors();
        }
        $this->assertAuthenticatedAs($user);
        expect(now()->greaterThan($user->fresh()->login_totp_code_valid_until))->toBeTrue();
    } finally {
        $this->app['env'] = $originalEnvironment;
    }
})->with([
    'explicit exception'         => ['production', ['review@example.com'], true],
    'explicit exception in prod' => ['prod', ['review@example.com'], true],
    'empty list'                 => ['production', [], false],
    'different account'          => ['prod', ['other@example.com'], false],
    'wildcard'                   => ['Production', ['review@*'], false],
    'different case'             => ['production', ['Review@example.com'], false],
]);
