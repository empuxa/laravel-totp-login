<?php

use Empuxa\TotpLogin\Requests\CodeRequest;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

it('commits rejected attempts and blocks the next code with a shared limiter', function (string $store) {
    if ($store === 'database') {
        Schema::create('otp_cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value');
            $table->integer('expiration');
        });
    }

    config([
        'cache.stores.otp'             => ['driver' => $store, 'connection' => 'testbench', 'table' => 'otp_cache'],
        'cache.limiter'                => 'otp',
        'totp-login.code.max_attempts' => 2,
    ]);
    app()->forgetInstance(RateLimiter::class);
    Illuminate\Support\Facades\RateLimiter::clearResolvedInstance(RateLimiter::class);
    $limiter = app(RateLimiter::class);
    $user = createUser();
    $request = new CodeRequest;
    $request->user = $user;
    $key = $request->throttleKey();
    $this->withSession(['email' => $user->email]);

    foreach ([1, 2] as $attempt) {
        $this->post(route('totp-login.code.handle'), ['code' => str_split('999999')])->assertSessionHasErrors('code');
        expect($limiter->attempts($key))->toBe($attempt);
    }
    $this->post(route('totp-login.code.handle'), ['code' => str_split('123456')])->assertSessionHasErrors('code');
    $this->assertGuest();

    $this->travel(61)->seconds();
    $this->post(route('totp-login.code.handle'), ['code' => str_split('123456')])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);
    expect($limiter->attempts($key))->toBe(0);
})->with(['database', 'array']);
