<?php

namespace Empuxa\TotpLogin\Exceptions;

use Exception;
use Illuminate\Http\RedirectResponse;

class MissingSessionInformation extends Exception
{
    public function render(): RedirectResponse
    {
        return redirect()->route('totp-login.identifier.form')->withErrors([
            config('totp-login.columns.identifier') => __('totp-login::controller.session_expired'),
        ]);
    }
}
