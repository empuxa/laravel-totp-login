<?php

use Empuxa\TotpLogin\Models\User;

it('redirects missing sessions to the identifier form', function () {
    $response = $this->get(route('totp-login.code.form'));

    $response->assertRedirect(route('totp-login.identifier.form'))->assertSessionHasErrors(['email' => __('totp-login::controller.session_expired')]);
});

it('can render code screen', function () {
    $response = $this
        ->withSession([
            config('totp-login.columns.identifier') => 'admin@example.com',
        ])
        ->get(route('totp-login.code.form'));

    $response->assertOk();
});

it('redirects when already logged in', function () {
    $this->withoutMiddleware();

    $user = User::create([
        'name'     => 'Admin',
        'email'    => 'admin@example.com',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);

    $response = $this->get(route('totp-login.code.form'));

    $response->assertRedirect();
});
