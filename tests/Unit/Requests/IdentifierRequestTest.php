<?php

use Empuxa\TotpLogin\Requests\IdentifierRequest;

it('scopes the opaque request key to the normalized identifier and IP', function () {
    $request = fn ($email, $ip) => IdentifierRequest::create('/', 'POST', ['email' => $email], [], [], ['REMOTE_ADDR' => $ip]);

    expect($request('TEST@example.com', '192.0.2.1')->throttleKey())
        ->toBe($request('test@example.com', '192.0.2.1')->throttleKey())
        ->not->toBe($request('test@example.com', '192.0.2.2')->throttleKey())
        ->not->toBe($request('other@example.com', '192.0.2.1')->throttleKey())
        ->not->toContain('example.com', '192.0.2.1');
});
