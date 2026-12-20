<?php

use Empuxa\TotpLogin\Requests\CodeRequest;
use Illuminate\Support\Facades\Config;

it('runs on allowed environment', function () {
    expect(CodeRequest::runsOnAllowedEnvironment(''))->toBeFalse();
    expect(CodeRequest::runsOnAllowedEnvironment())->toBeFalse();

    Config::set('totp-login.superpin.pin', 333333);
    Config::set('totp-login.superpin.environments', ['production']);

    $data = [
        'production' => false,
        'prod*'      => false,
        'staging'    => false,
        'testing'    => false,
        'local'      => false,
    ];

    foreach ($data as $environment => $expected) {
        expect(CodeRequest::runsOnAllowedEnvironment($environment))->toBe($expected);
    }

    Config::set('totp-login.superpin.environments', ['staging']);

    expect(CodeRequest::runsOnAllowedEnvironment('staging'))->toBeFalse();
});
