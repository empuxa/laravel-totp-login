# Security policy

## Reporting a vulnerability

Please [contact the maintainer privately](https://marcoraddatz.com/contact). Include the package, PHP and Laravel versions, the cache driver and the expected behavior. Omit real login codes and personal data. We acknowledge reporters who wish to be credited.

## Supported environments

The 8.x line targets Laravel 12.77+ with PHP 8.2–8.5 and Laravel 13.46+ with PHP 8.3–8.6. Follow the [Laravel support policy](https://laravel.com/docs/13.x/releases) and install security updates promptly. Audit each consuming application's lockfile with `composer audit --locked`. The library's development lockfile is not distributed.

Version 7.2.0 adds recipient-bound codes and backports atomic code consumption and persistence of failed attempts with a database cache. Legacy 7.x installations should leave the superpin unset and remove all bypassing identifiers. Laravel 9–11 are outside the 8.x support matrix.

## Deployment

- Use a shared cache with atomic locks, a shared limiter store and correctly configured trusted proxies.
- Keep login outside enclosing transactions that may roll back. If another transaction controls the user connection, isolate the limiter on Redis or another connection.
- Set notification transport timeouts below the 120-second send lock. The package checks synchronous notification receipts and exceptions. After-response delivery still runs in the HTTP worker. Handle queued delivery failures in the application.
- Use a unique identifier within the login scope. Keep OTP hashes and expiry fields out of serialized user data and never log raw authentication requests.
- In 8.x, superpins are disabled outside `local` and `testing`. HTTP delivery defaults to request termination. Verify that the server flushes responses before termination. Synchronous delivery, account lookup and custom listeners can still reveal timing differences despite neutral messages.
- Tune the per-IP request ceiling for peak traffic behind shared networks. A successful verification preserves other users’ failed checks on the same IP.
