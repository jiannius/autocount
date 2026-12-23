# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A Laravel package (`jiannius/autocount`) that wraps the Autocount accounting software's HTTP API. It is not a standalone application — it's a library consumed by Laravel apps via Composer.

- PSR-4 root: `Jiannius\Autocount\` → `src/`
- Service provider auto-registered via `composer.json` → `extra.laravel.providers`
- Container binding: `app('autocount')` returns a fresh `Autocount` instance (`AutocountServiceProvider::boot`)

There is no build step and no lint config. Tests are Pest on Testbench: `vendor/bin/pest` (the dev harness needs PHP >= 8.4, which Pest 5 requires).

## Architecture

### The `Autocount` class is a trait composition

`src/Autocount.php` is intentionally thin: a constructor that pulls config from `services.autocount.*` (`url`, `app_id`, `user_id`, `password`), plus token handling and a single `callApi()` method. Every resource-specific method (invoice/debtor/creditor/cashbook/etc. CRUD) lives in its own trait under `src/Traits/` and is `use`d into the main class.

When adding support for a new Autocount API resource, the pattern is:

1. Create `src/Traits/<Resource>.php` with methods like `create<Resource>`, `get<Resource>s`, `update<Resource>`, `delete<Resource>s`.
2. Inside each method, call `$this->callApi(uri: '<Resource>/...', method: 'POST', data: ...)` — never call `Http::*` directly. `callApi` handles the cached JWT, the `AppId` header, and the response-level `Status === 'Fail'` check.
3. Document the upstream payload as a PHPDoc block above the method (see `Traits/Invoice.php`, `Traits/CashBook.php`). These docblocks are the de-facto API spec — Autocount's docs are not in the repo.
4. Register the trait with a `use` statement at the top of `src/Autocount.php`.

### Token & error conventions

- Token is cached in Laravel's cache under `autocount_token_<app_id>` by `getToken()`. It is cached until 5 minutes before the JWT `exp` (1 hour if `exp` is unreadable), and `callApi()` forgets it, logs in again and replays the request once — but only when the response is 500 "Stream was not readable" (what an expired token gets, not 401) or 401, and the token was not minted during that same call. Any other failure is never replayed, so a POST that reached the handler cannot post twice.
- Failures are typed, all extending `\Exception`, under `Jiannius\Autocount\Exceptions\`. A consumer classifies by SHORT NAME, so `AutocountRefused` and `AutocountLoginFailed` must never be renamed:
  - `AutocountRefused` — HTTP 2xx with `Status === 'Fail'`; the message is Autocount's raw `Message`. Every trait's `Status === 'Fail'` re-check throws this too.
  - `AutocountLoginFailed` — no token could be obtained, so nothing was sent: login HTTP/connection failure (original kept as `previous`), no `JWTToken` in the reply, and missing config (url, app id, user id, password).
  - `AutocountUnreachable` — `ConnectionException` (connection error or timeout) from the real request; original kept as `previous`. Outcome of a write is unknown.
  - `AutocountServerError` — 5xx, or a 2xx whose non-empty body is not JSON; code is the HTTP status, `RequestException` kept as `previous`. Outcome of a write is unknown.
  - A 4xx stays the original `RequestException` (consumers already treat it as a refusal). When `setFailedCallback()` is set, a failed HTTP response goes to the callback instead of being thrown (the not-JSON check is skipped then).
- `getX()` methods rethrow the original exception (`throw $e`) — never flatten it into a plain `\Exception`, that would hide the type. New read methods must do the same.
- An outage must never read as "record not found". `isRecordNotFound()` is the only place that decides absence from text — never match the message in a trait. It answers false for a transport or login failure and for a 5xx. A 4xx other than 401/403 counts only when its JSON body is Autocount's own `Status: Fail`, and then its `Message` is judged by the same rules (a missing cash book is answered that way, with HTTP 400); a plain-text or HTML 404 is not absence. (With `setFailedCallback()` set, a failed response is the callback's to judge and these HTTP rules do not apply.) It also answers false for a message holding one of `Autocount::FAILURE_WORDINGS` (SQL, connection, login, timeout, deadlock, a missing server, method or file, something that could not load) or naming an account book, database, connection or server as the missing thing, whatever else it says. Don't add "required property": "Required property 'AccNo' not found." is how a read that matches nothing is answered. Autocount wraps what a lookup said in "Exception on Get … :", a plain miss included ("… : Record not found", "… : The source contains no DataRows."), so after the `FAILURE_WORDINGS` check that leading envelope is dropped and the rest judged by the same rules: an existence probe that throws on a miss can never create the record. Any other "exception" is a failure, unless the DataRows wording is there. The list cannot be complete — an unlisted failure that says "not found" still reads as absence — so when unsure whether a wording means absence, add it to the list. Autocount reports a lost database as HTTP 200 `Status: Fail` with "... The server was not found or was not accessible ...", so that is an `AutocountRefused`.
- `AutocountRefused`, or a 4xx carrying `Status: Fail`, does not always mean a write changed nothing. When its message reports a SQL or connection failure (as above), the handler may have broken part-way and the reply does not say how far it got: treat a `createX`/`updateX`/`deleteX`/`cancelX` outcome as unknown, and read the record back before sending it again. The exception is a login: it fails as `AutocountLoginFailed` and nothing was sent.
- Timeouts: `setTimeout(int)` / `setConnectTimeout(int)` (chainable) apply to every request including the login call; unset, Laravel's defaults (30s / 10s) stand. They are applied through `applyTimeouts()`, so a subclass overriding `sendRequest()` should pass its request through it.
- `onRequest(callable)` registers one listener, called once per HTTP attempt (login `Server/Login`, the request, and the replay) as `fn(string $uri, ?int $status, int $durationMs, string $outcome)`. Outcomes: `ok`, `refused`, `expired_token` (a cached token was rejected; the next call with the same uri is its replay), `http_error` (other 4xx), `server_error`, `unreachable` (status null). Never the body, headers, token or payload; a listener that throws is ignored. It fires from `track()`, which `sendRequest()` and the login call use — a subclass replacing `sendRequest()` wholesale loses events for its own request unless it wraps the send in `track()`.
- `ensureToken(): int` returns a cached or fresh token's real seconds until JWT `exp` (3600 if `exp` is unreadable); login failure throws `AutocountLoginFailed`.
- `Autocount::READS` (also `Autocount::readEndpoints()`) lists every read (`…/Get…`) endpoint the traits call. When you add a `getX()` for a new endpoint, add its uri there — `tests/ReadsTest.php` fails otherwise.
- Several traits also re-check `Status === 'Fail'` after `callApi()` returns — this is a defensive double-check (the inner `callApi` already throws on top-level fail, but list responses may contain per-row statuses). When mirroring this in a new trait, follow the convention of the closest existing trait.
- `getX()` methods swallow "not found" errors and return `[]` (see `getInvoices`, `getCashBooks`), deciding with `$this->isRecordNotFound($e)`. Match this idiom in new read methods so callers don't need try/catch for empty-result cases, and add the method to the `swallowing reads` dataset in `tests/OutageTest.php`.

### Eloquent side: `HasAutocountFields`

`src/Models/Traits/HasAutocountFields.php` is mixed into the **consumer app's** Eloquent models to store the mapping between local records and Autocount codes (debtor code, creditor code, accounting codes, plus raw `request`/`response` payloads for audit). It uses a morph-many relation to `AutocountField` and the typed field is keyed by `AutocountFieldType` enum (`src/Enums/AutocountFieldType.php`).

Important: this trait references `App\Models\AutocountField` (the consumer app's model), not `Jiannius\Autocount\Models\AutocountField`. Consumers are expected to extend or alias the package model into their `App\Models` namespace. If you change the field types or the trait, keep this consumer-side coupling in mind.

The single migration `database/migrations/autocount_001_autocount_fields.php` creates the `autocount_fields` table (ulid pk, morphable parent, json `data`). The `HasAutocountFieldsObserver` deletes related fields when the parent model is deleted, including soft-deleted parents (`withoutGlobalScopes()`).

## Consumer setup (for reference)

A consuming app needs `config/services.php` entries:

```php
'autocount' => [
    'url' => env('AUTOCOUNT_URL'),
    'app_id' => env('AUTOCOUNT_APP_ID'),
    'user_id' => env('AUTOCOUNT_USER_ID'),
    'password' => env('AUTOCOUNT_PASSWORD'),
],
```

Settings can also be overridden per-call via `setUrl()`, `setAppId()`, `setUserId()`, `setPassword()`, `setFailedCallback()` — all chainable.

## Working in this repo

- `composer install` to pull deps. There is nothing else to "run" — this is a library.
- When debugging upstream API behavior, the fastest path is `$autocount->testConnection()` (returns bool, clears the cached token on success so the next call re-authenticates).
- Commit style from history: `ft:` for features, `fix:` for fixes (see `git log --oneline`).
