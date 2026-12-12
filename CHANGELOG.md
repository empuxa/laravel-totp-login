# Changelog

All notable changes to `laravel-totp-login` will be documented in this file.

## Unreleased

- Bind code-attempt limits to the resolved account, independent of identifier spelling.
- Expire undelivered codes on synchronous notification failure so automatic retries work, while preserving newer codes.

- Consume successful codes within the validation transaction and persist replacement codes before sending them.
- Limit successful requests and resends per account/IP; return neutral account and code responses.
- Reuse resolved users, derive default validation from code length and allow the exact configured number of attempts.
- Bundle local Alpine/Tailwind assets with browser coverage. Republish assets and merge customized views on upgrade.
- Correct hash-path tests, support configured hash algorithms for missing codes, and document deferred database concurrency verification.
- Update safe dependency minimums and add CI audits. Laravel 9–11 security support remains a documented release blocker; superpin exceptions remain unchanged.

See the README's upgrade notes for changed responses, translations, cache keys and configuration defaults.

## 7.1.1 (unreleased)

- Persist failed verification attempts when the limiter shares the user database connection.
- Consume each accepted code under the user row lock and log in the verified model.
- Commit replacement codes before delivery and expire undelivered codes without overwriting newer ones.
- Test concurrent verification on MySQL and PostgreSQL. Remove the bundled Composer executable.

## v7.1.0 - 2026-02-28

### What's Changed

* feat: add support for Laravel 13 by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/34

**Full Changelog**: https://github.com/empuxa/laravel-totp-login/compare/v7.0.0...v7.1.0

## v7.0.0 - 2026-02-22

v7 brings a lot of security improvements and events for any failed log in case.

### Breaking Changes

#### Code changes

The `getUserModel()` method in `BaseRequest` now has an additional `$lock` parameter:

```
public function getUserModel(?string $identifier = null, bool $lock = false): ?Model


```
While this is not a real breaking change per se it might lead to issues if you did manually override it.

#### Logical Changes

The Laravel `Lockout` event is now sent on the identifier and code handler, not only on on the identifier handler.

### What's Changed

* feat: add atomic locks by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/25
* feat: add error events by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/23
* feat: prevent timing attacks and add code docs by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/29
* feat: send different events on lockout by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/30
* Bump actions/checkout from 5 to 6 by @dependabot[bot] in https://github.com/empuxa/laravel-totp-login/pull/31
* feat: add PHP 8.5 to tests by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/32
* Bump dependabot/fetch-metadata from 2.4.0 to 2.5.0 by @dependabot[bot] in https://github.com/empuxa/laravel-totp-login/pull/33

**Full Changelog**: https://github.com/empuxa/laravel-totp-login/compare/v6.3.0...v7.0.0

## v6.3.0 - 2025-10-30

### What's Changed

* Bump actions/checkout from 4 to 5 by @dependabot[bot] in https://github.com/empuxa/laravel-totp-login/pull/20
* Bump aglipanci/laravel-pint-action from 2.5 to 2.6 by @dependabot[bot] in https://github.com/empuxa/laravel-totp-login/pull/19
* Bump stefanzweifel/git-auto-commit-action from 5 to 6 by @dependabot[bot] in https://github.com/empuxa/laravel-totp-login/pull/18
* Bump stefanzweifel/git-auto-commit-action from 6 to 7 by @dependabot[bot] in https://github.com/empuxa/laravel-totp-login/pull/21
* feat: drop PHP 8.1 support by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/27
* feat: upgrade PEST by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/26
* refactor: remove styleci config by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/28
* feat: avoid session fixation by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/24

**Full Changelog**: https://github.com/empuxa/laravel-totp-login/compare/v6.2.0...v6.3.0

## v6.2.0 - 2025-06-02

### What's Changed

* refactor: use PEST instead of PHPUnit by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/17

**Full Changelog**: https://github.com/empuxa/laravel-totp-login/compare/v6.1.0...v6.2.0

## v6.1.0 - 2025-06-02

### What's Changed

* Bump dependabot/fetch-metadata from 2.2.0 to 2.3.0 by @dependabot in https://github.com/empuxa/laravel-totp-login/pull/12
* Bump aglipanci/laravel-pint-action from 2.4 to 2.5 by @dependabot in https://github.com/empuxa/laravel-totp-login/pull/13
* Bump dependabot/fetch-metadata from 2.3.0 to 2.4.0 by @dependabot in https://github.com/empuxa/laravel-totp-login/pull/15
* feat: add support for Laravel 12 and PHP 8.4 by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/16

**Full Changelog**: https://github.com/empuxa/laravel-totp-login/compare/v6.0.1...v6.1.0

## v6.0.1 - 2024-11-16

### What's Changed

* fix: reduce default box size in mail to fit smaller screens by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/11

**Full Changelog**: https://github.com/empuxa/laravel-totp-login/compare/v6.0.0...v6.0.1

## v6.0.0 - 2024-10-25

### What's Changed

* feat!: redirect the user if there is an active session by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/10

**Full Changelog**: https://github.com/empuxa/laravel-totp-login/compare/v5.0.0...v6.0.0

## v5.0.0 - 2024-09-17

### What's Changed

* Bump dependabot/fetch-metadata from 2.0.0 to 2.2.0 by @dependabot in https://github.com/empuxa/laravel-totp-login/pull/6
* change: wording by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/7
* feat!: bypass superpin environment settings by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/8
* feat: localize timestamp in notification by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/9

### New Contributors

* @dependabot made their first contribution in https://github.com/empuxa/laravel-totp-login/pull/6

**Full Changelog**: https://github.com/empuxa/laravel-totp-login/compare/v4.0.0...v5.0.0

## v4.0.0 - 2024-04-22

The repo has been renamed from `laravel-pin-login` to `laravel-totp-login` to better describe its current login mechanism.

Besides that, there were little improvements to the wording/translations and minor code improvements.

### What's Changed

* Change: Fixed package name by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/1
* Change: Rename methods [BC] by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/2
* Change: Rename variables by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/3
* Fix: Update translation in email footer by @marcoraddatz in https://github.com/empuxa/laravel-totp-login/pull/4

### New Contributors

* @marcoraddatz made their first contribution in https://github.com/empuxa/laravel-totp-login/pull/1

**Full Changelog**: https://github.com/empuxa/laravel-totp-login/compare/v3.0.1...v4.0.0

## v3.0.1 - 2024-04-17

### What's Changed

* Bump aglipanci/laravel-pint-action from 2.3.1 to 2.4 by @dependabot in https://github.com/empuxa/laravel-pin-login/pull/13
* Bump dependabot/fetch-metadata from 1.6.0 to 2.0.0 by @dependabot in https://github.com/empuxa/laravel-pin-login/pull/12
* Fix: Impossible sign in when the PIN has a leading zero by @marcoraddatz in https://github.com/empuxa/laravel-pin-login/pull/14

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/compare/v3.0.0...v3.0.1

## v3.0.0 - 2024-03-15

### What's Changed

* Feat: Added support for Laravel 11 by @marcoraddatz in https://github.com/empuxa/laravel-pin-login/pull/11

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/compare/v2.0.2...v3.0.0

## v2.0.2 - 2024-03-15

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/compare/v2.0.1...v2.0.2

## v2.0.1 - 2024-03-15

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/compare/v2.0.0...v2.0.1

## v2.0.0 - 2024-03-15

### What's Changed

* Bump aglipanci/laravel-pint-action from 2.3.0 to 2.3.1 by @dependabot in https://github.com/empuxa/laravel-pin-login/pull/8
* Bump actions/dependency-review-action from 3 to 4 by @dependabot in https://github.com/empuxa/laravel-pin-login/pull/9
* Feat: Added events to config (breaking change) by @marcoraddatz in https://github.com/empuxa/laravel-pin-login/pull/10

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/compare/v1.3.0...v2.0.0

## v1.3.0 - 2023-11-13

### What's Changed

- Bump aglipanci/laravel-pint-action from 2.2.0 to 2.3.0 by @dependabot in https://github.com/empuxa/laravel-pin-login/pull/7
- Bump stefanzweifel/git-auto-commit-action from 4 to 5 by @dependabot in https://github.com/empuxa/laravel-pin-login/pull/5
- Bump actions/checkout from 3 to 4 by @dependabot in https://github.com/empuxa/laravel-pin-login/pull/6

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/compare/v1.2.1...v1.3.0

## v1.2.1 - 2023-10-03

### What's Changed

- Bump dependabot/fetch-metadata from 1.5.1 to 1.6.0 by @dependabot in https://github.com/empuxa/laravel-pin-login/pull/2
- Bump actions/dependency-review-action from 2 to 3 by @dependabot in https://github.com/empuxa/laravel-pin-login/pull/3
- Bump actions/checkout from 3 to 4 by @dependabot in https://github.com/empuxa/laravel-pin-login/pull/4

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/compare/v1.2.0...v1.2.1

## v1.2.0 – SuperPIN - 2023-06-27

- added a super PIN login option (see config for details)

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/compare/v1.1.2...v1.2.0

## v1.1.2 - 2023-06-26

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/compare/v1.1.1...v1.1.2

## v1.1.1 - 2023-06-26

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/compare/v1.1.0...v1.1.1

## v1.1.0 - 2023-06-26

- Moved logic to PIN request class
- Enable throttling via config

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/compare/v1.0.0...v1.1.0

## v1.0.0 - 2023-06-26

🎂 Initial release

**Full Changelog**: https://github.com/empuxa/laravel-pin-login/commits/v1.0.0
