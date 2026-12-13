<?php

namespace Empuxa\TotpLogin\Middleware;

use Closure;
use Illuminate\Http\Request;

final class ForgetLoginCode
{
    public function handle(Request $request, Closure $next): mixed
    {
        try {
            return $next($request);
        } finally {
            // Laravel flashes input on validation redirects, including failures of other fields.
            if ($request->hasSession()) {
                $request->session()->forget('_old_input.code');
            }
        }
    }
}
